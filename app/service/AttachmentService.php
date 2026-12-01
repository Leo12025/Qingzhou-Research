<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use think\file\UploadedFile;

final class AttachmentService
{
    public const MAX_SIZE = 10485760;
    public const MAX_ANSWER_FILES = 5;
    public const TOKEN_TTL = 600;
    public const SIGNED_URL_TTL = 3600;

    private const ALLOWED_OWNER_TYPES = ['question', 'option', 'survey', 'success_page'];

    private const MIME_BY_EXTENSION = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv',
        'xml' => 'application/xml',
        'html' => 'text/html',
    ];

    private const EXTENSION_BY_MIME = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/csv' => 'csv',
        'application/xml' => 'xml',
        'text/xml' => 'xml',
        'text/html' => 'html',
    ];

    public static function sign(array $payload, int $teamId): array
    {
        return self::issueSign($payload, $teamId, self::ALLOWED_OWNER_TYPES, []);
    }

    /**
     * 答题端图片上传凭证：凭证绑定答题会话与题目，回调只能写回该会话。
     */
    public static function signForAnswer(
        array $payload,
        int $teamId,
        string $sessionToken,
        int $sessionId,
        int $questionId,
        string $questionCode
    ): array {
        self::assertAnswerImageMime((string) ($payload['mime_type'] ?? ''));
        self::assertAnswerAttachmentSlots($sessionId, $questionId);

        $body = $payload;
        $body['owner_type'] = 'answer';
        $body['owner_id'] = $sessionId;
        $result = self::issueSign($body, $teamId, ['answer'], [
            'owner_type' => 'answer',
            'owner_id' => $sessionId,
            'session_id' => $sessionId,
            'question_id' => $questionId,
            'question_code' => strtoupper(trim($questionCode)),
        ]);
        $result['upload_url'] = '/api/s/sessions/' . rawurlencode($sessionToken) . '/uploads/callback';

        return $result;
    }

    /**
     * 答题端图片回调：在通用校验之外复核会话与题目归属，并写入引用绑定。
     */
    public static function callbackForAnswer(
        array $payload,
        UploadedFile $file,
        int $teamId,
        int $sessionId,
        int $questionId,
        string $questionCode
    ): array {
        $claims = self::decodePayloadToken((string) ($payload['token'] ?? ''));
        if (
            $claims === null
            || ($claims['owner_type'] ?? '') !== 'answer'
            || (int) ($claims['owner_id'] ?? 0) !== $sessionId
            || (int) ($claims['session_id'] ?? 0) !== $sessionId
            || (int) ($claims['question_id'] ?? 0) !== $questionId
            || (string) ($claims['question_code'] ?? '') !== strtoupper(trim($questionCode))
            || (int) ($claims['team_id'] ?? 0) !== $teamId
        ) {
            throw ApiException::validation('上传凭证与当前答题会话不匹配', [
                'token' => ['请重新申请上传凭证'],
            ]);
        }

        self::assertAnswerAttachmentSlots($sessionId, $questionId);
        $result = self::callback($payload, $file, $teamId);
        Db::table('attachment_links')->insert([
            'owner_type' => 'answer',
            'owner_id' => $sessionId,
            'attachment_id' => (int) $result['id'],
            'position' => $questionId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $result;
    }

    /**
     * 保存答案后重建答题附件引用；被移除的引用会释放附件文件。
     *
     * @param array<int, array<int, int>> $keepByQuestion
     */
    public static function syncAnswerLinks(int $sessionId, int $teamId, array $keepByQuestion): void
    {
        $keep = [];
        foreach ($keepByQuestion as $questionId => $ids) {
            if (!is_array($ids)) {
                continue;
            }
            foreach ($ids as $id) {
                $attachmentId = (int) $id;
                if ($attachmentId > 0) {
                    $keep[$attachmentId] = (int) $questionId;
                }
            }
        }

        $links = Db::table('attachment_links')
            ->where('owner_type', 'answer')
            ->where('owner_id', $sessionId)
            ->select()
            ->toArray();
        foreach ($links as $link) {
            $row = is_array($link) ? $link : $link->toArray();
            $attachmentId = (int) ($row['attachment_id'] ?? 0);
            if (!isset($keep[$attachmentId])) {
                Db::table('attachment_links')->where('id', (int) $row['id'])->delete();
                self::cleanupAttachmentIfOrphan($attachmentId, $teamId);
                continue;
            }
            if ((int) ($row['position'] ?? 0) !== $keep[$attachmentId]) {
                Db::table('attachment_links')->where('id', (int) $row['id'])->update([
                    'position' => $keep[$attachmentId],
                ]);
            }
            unset($keep[$attachmentId]);
        }

        $now = date('Y-m-d H:i:s');
        foreach ($keep as $attachmentId => $questionId) {
            Db::table('attachment_links')->insert([
                'owner_type' => 'answer',
                'owner_id' => $sessionId,
                'attachment_id' => $attachmentId,
                'position' => $questionId,
                'created_at' => $now,
            ]);
        }
    }

    /**
     * @return array<int, int> attachment_id => question_id
     */
    public static function answerAttachmentMap(int $sessionId, int $teamId): array
    {
        $rows = Db::table('attachment_links')
            ->join('attachments', 'attachments.id=attachment_links.attachment_id')
            ->where('attachment_links.owner_type', 'answer')
            ->where('attachment_links.owner_id', $sessionId)
            ->where('attachments.owner_type', 'team')
            ->where('attachments.owner_id', $teamId)
            ->field('attachment_links.attachment_id, attachment_links.position')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $item = is_array($row) ? $row : $row->toArray();
            $map[(int) $item['attachment_id']] = (int) $item['position'];
        }

        return $map;
    }

    public static function callback(array $payload, UploadedFile $file, int $teamId): array
    {
        if (!$file->isValid()) {
            throw ApiException::validation('上传文件无效', ['file' => ['请重新上传']]);
        }

        $key = (string) ($payload['key'] ?? '');
        $token = self::decodePayloadToken((string) ($payload['token'] ?? ''));
        if ($token === null) {
            throw ApiException::validation('上传凭证无效', ['token' => ['凭证格式错误']]);
        }
        if (($token['key'] ?? '') !== $key || (int) ($token['team_id'] ?? 0) !== $teamId) {
            throw ApiException::validation('上传凭证无效', ['token' => ['凭证与当前团队不匹配']]);
        }
        if ((int) ($token['expire'] ?? 0) <= time()) {
            throw ApiException::validation('上传凭证已过期', ['token' => ['请重新申请上传凭证']]);
        }
        if (!self::validKey($key, $teamId)) {
            throw ApiException::validation('上传路径不合法', ['key' => ['上传路径格式错误']]);
        }

        $expectedSize = (int) ($token['size'] ?? 0);
        $actualSize = (int) $file->getSize();
        if ($expectedSize <= 0 || $expectedSize > self::MAX_SIZE || $actualSize !== $expectedSize) {
            throw ApiException::validation('文件大小与上传凭证不一致', ['file' => ['请按预签名大小上传']]);
        }

        $extension = strtolower((string) pathinfo($key, PATHINFO_EXTENSION));
        $expectedMime = self::MIME_BY_EXTENSION[$extension] ?? '';
        if ($expectedMime === '') {
            throw ApiException::validation('文件扩展名不受支持', ['key' => ['不支持的文件类型']]);
        }

        $tempPath = $file->getPathname();
        $mimeType = self::detectMime($tempPath, $expectedMime);
        if ($mimeType !== $expectedMime) {
            throw ApiException::validation('文件内容与扩展名不一致', [
                'file' => ['文件内容与声明的类型不匹配'],
            ]);
        }

        $destination = self::resolvePath($key, $teamId);
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw ApiException::internalError();
        }

        $content = file_get_contents($tempPath);
        if ($content === false || file_put_contents($destination, $content) === false) {
            throw ApiException::internalError();
        }

        $originalName = self::safeFileName($file->getOriginalName());
        if ($originalName === '') {
            $originalName = basename($key);
        }

        $now = date('Y-m-d H:i:s');
        $id = Db::table('attachments')->insertGetId([
            'owner_type' => 'team',
            'owner_id' => $teamId,
            'disk' => 'local',
            'path' => $key,
            'original_name' => $originalName,
            'mime_type' => $mimeType,
            'size' => $actualSize,
            'sha256' => hash_file('sha256', $destination),
            'created_at' => $now,
        ]);

        return [
            'id' => (int) $id,
            'url' => '/uploads/' . $key,
            'path' => $key,
            'mime_type' => $mimeType,
            'size' => $actualSize,
        ];
    }

    /**
     * 将服务端已生成的本地文件登记为团队附件（用于 XLSX 单元格图片导入）。
     *
     * @return array{id: int, url: string, path: string, mime_type: string, size: int}
     */
    public static function storeLocalFile(string $source, int $teamId, string $originalName, string $mime): array
    {
        $mime = self::normalizeMime(strtolower(trim($mime)));
        if (!isset(self::EXTENSION_BY_MIME[$mime])) {
            throw ApiException::validation('图片格式不受支持', ['file' => ['仅支持 PNG、JPG、GIF、WebP']]);
        }
        if (!is_file($source)) {
            throw ApiException::validation('图片文件不存在');
        }
        $size = (int) filesize($source);
        if ($size <= 0 || $size > self::MAX_SIZE) {
            throw ApiException::validation('图片大小不合法');
        }

        $key = sprintf(
            'team/%d/%s/%s.%s',
            $teamId,
            date('Ymd'),
            bin2hex(random_bytes(12)),
            self::EXTENSION_BY_MIME[$mime]
        );
        $destination = self::resolvePath($key, $teamId);
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw ApiException::internalError();
        }
        if (!copy($source, $destination)) {
            throw ApiException::internalError();
        }

        $safeName = self::safeFileName($originalName);
        if ($safeName === '') {
            $safeName = basename($key);
        }
        $id = (int) Db::table('attachments')->insertGetId([
            'owner_type' => 'team',
            'owner_id' => $teamId,
            'disk' => 'local',
            'path' => $key,
            'original_name' => $safeName,
            'mime_type' => $mime,
            'size' => $size,
            'sha256' => hash_file('sha256', $destination),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'id' => $id,
            'url' => '/uploads/' . $key,
            'path' => $key,
            'mime_type' => $mime,
            'size' => $size,
        ];
    }

    public static function signedUrl(int $id, int $teamId): array
    {
        return self::buildSignedUrl(self::findForTeam($id, $teamId));
    }

    public static function signedUrlForAttachment(int $id): array
    {
        $row = Db::table('attachments')
            ->where('id', $id)
            ->where('owner_type', 'team')
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return self::buildSignedUrl(is_array($row) ? $row : $row->toArray());
    }

    public static function signedUrlForAttachmentOnce(int $id): array
    {
        $row = Db::table('attachments')
            ->where('id', $id)
            ->where('owner_type', 'team')
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return self::buildSignedUrl(is_array($row) ? $row : $row->toArray(), true);
    }

    private static function buildSignedUrl(array $attachment, bool $once = false): array
    {
        $teamId = (int) ($attachment['owner_id'] ?? 0);
        $expire = time() + self::SIGNED_URL_TTL;
        $payload = [
            'id' => (int) $attachment['id'],
            'expire' => $expire,
            'team_id' => $teamId,
            'path' => (string) $attachment['path'],
        ];
        if ($once) {
            $payload['once'] = 1;
            $payload['jti'] = bin2hex(random_bytes(16));
        }
        $token = self::encodePayloadToken($payload);

        if ($once) {
            Db::table('download_tokens')->insert([
                'token_hash' => hash('sha256', $token),
                'attachment_id' => (int) $attachment['id'],
                'team_id' => $teamId,
                'expires_at' => date('Y-m-d H:i:s', $expire),
                'used_at' => null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $query = ['token' => $token, 'expire' => $expire];
        if ($once) {
            $query['once'] = 1;
        }

        return [
            'url' => '/api/v1/attachments/' . (int) $attachment['id'] . '/download?'
                . http_build_query($query),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expire),
        ];
    }

    /**
     * @return array{path: string, mime_type: string, original_name: string}
     */
    public static function download(int $id, string $token, int $expire): array
    {
        if ($expire <= time() || $expire > time() + self::SIGNED_URL_TTL) {
            throw ApiException::of('SIGNED_URL_EXPIRED', '附件链接已过期', 403);
        }

        // team_id is part of the signed payload and is verified before this lookup.
        $claims = self::decodeDownloadToken($token);
        if (
            $claims === null
            || (int) ($claims['id'] ?? 0) !== $id
            || (int) ($claims['expire'] ?? 0) !== $expire
        ) {
            throw ApiException::authForbidden();
        }

        $teamId = (int) ($claims['team_id'] ?? 0);
        $attachment = self::findForTeam($id, $teamId);
        if (!hash_equals((string) $claims['path'], (string) $attachment['path'])) {
            throw ApiException::authForbidden();
        }
        if ((int) ($claims['once'] ?? 0) === 1) {
            self::consumeDownloadToken($token);
        }

        $path = self::resolvePath((string) $attachment['path'], $teamId);
        if (!is_file($path)) {
            throw ApiException::of('ATTACHMENT_NOT_FOUND', '附件文件不存在', 404);
        }

        return [
            'path' => $path,
            'mime_type' => (string) $attachment['mime_type'],
            'original_name' => (string) $attachment['original_name'],
        ];
    }

    public static function delete(int $id, int $teamId): array
    {
        $attachment = self::findForTeam($id, $teamId);
        $attachmentId = (int) $attachment['id'];

        $referenced = Db::table('attachment_links')
            ->where('attachment_id', $attachmentId)
            ->limit(1)
            ->find();
        if ($referenced !== null) {
            throw ApiException::validation('附件仍被引用，无法删除', [
                'attachment_id' => ['请先移除所有引用后再删除'],
            ]);
        }

        $path = self::resolvePath((string) $attachment['path'], $teamId);
        Db::table('attachments')->where('id', $attachmentId)->delete();
        if (is_file($path)) {
            @unlink($path);
        }

        return ['deleted' => true];
    }

    /**
     * 清洗后的 HTML 中的附件引用绑定。调用方需保证草稿已写入 structured tables。
     *
     * @param array<int, int> $oldQuestionIds
     * @param array<int, int> $oldOptionIds
     */
    public static function syncLinks(
        array $draft,
        int $surveyId,
        int $teamId,
        array $oldQuestionIds = [],
        array $oldOptionIds = []
    ): void {
        $teamAttachmentIds = Db::table('attachments')
            ->where('owner_type', 'team')
            ->where('owner_id', $teamId)
            ->column('id');
        $teamAttachmentIds = array_map('intval', $teamAttachmentIds);

        $currentQuestionIds = [];
        $currentOptionIds = [];
        foreach ($draft['groups'] ?? [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group['questions'] ?? [] as $question) {
                if (!is_array($question)) {
                    continue;
                }
                $questionId = (int) ($question['db_id'] ?? 0);
                if ($questionId > 0) {
                    $currentQuestionIds[] = $questionId;
                }
                foreach ($question['options'] ?? [] as $option) {
                    if (!is_array($option)) {
                        continue;
                    }
                    $optionId = (int) ($option['db_id'] ?? 0);
                    if ($optionId > 0) {
                        $currentOptionIds[] = $optionId;
                    }
                }
            }
        }

        $ownerIds = array_values(array_unique(array_merge(
            [$surveyId],
            array_map('intval', $oldQuestionIds),
            array_map('intval', $oldOptionIds),
            $currentQuestionIds,
            $currentOptionIds
        )));
        if ($teamAttachmentIds !== []) {
            Db::table('attachment_links')
                ->whereIn('attachment_id', $teamAttachmentIds)
                ->where('owner_type', 'survey')
                ->where('owner_id', $surveyId)
                ->delete();
            Db::table('attachment_links')
                ->whereIn('attachment_id', $teamAttachmentIds)
                ->where('owner_type', 'success_page')
                ->where('owner_id', $surveyId)
                ->delete();
            if ($ownerIds !== []) {
                Db::table('attachment_links')
                    ->whereIn('attachment_id', $teamAttachmentIds)
                    ->whereIn('owner_type', ['question', 'option'])
                    ->whereIn('owner_id', $ownerIds)
                    ->delete();
            }
        }

        $references = [];
        self::pushReferences($references, 'survey', $surveyId, (string) ($draft['title'] ?? ''));
        self::pushReferences($references, 'survey', $surveyId, (string) ($draft['description'] ?? ''));
        foreach ($draft['groups'] ?? [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group['questions'] ?? [] as $question) {
                if (!is_array($question)) {
                    continue;
                }
                $questionId = (int) ($question['db_id'] ?? 0);
                if ($questionId > 0) {
                    self::pushReferences($references, 'question', $questionId, (string) ($question['title'] ?? ''));
                    self::pushReferences($references, 'question', $questionId, (string) ($question['description'] ?? ''));
                }
                foreach ($question['options'] ?? [] as $option) {
                    if (!is_array($option)) {
                        continue;
                    }
                    $optionId = (int) ($option['db_id'] ?? 0);
                    if ($optionId > 0) {
                        self::pushReferences($references, 'option', $optionId, (string) ($option['label'] ?? ''));
                    }
                }
            }
        }
        $settings = is_array($draft['settings'] ?? null) ? $draft['settings'] : [];
        self::pushReferences($references, 'success_page', $surveyId, (string) ($settings['success_text'] ?? ''));
        $theme = is_array($settings['theme'] ?? null) ? $settings['theme'] : [];
        $logoId = (int) ($theme['logo_attachment_id'] ?? 0);
        if ($logoId > 0) {
            $references[] = [
                'owner_type' => 'survey',
                'owner_id' => $surveyId,
                'attachment_ids' => [$logoId],
                'position' => 0,
            ];
        }

        $validIds = array_fill_keys($teamAttachmentIds, true);
        $now = date('Y-m-d H:i:s');
        foreach ($references as $reference) {
            foreach ($reference['attachment_ids'] as $index => $attachmentId) {
                if (!isset($validIds[$attachmentId])) {
                    throw ApiException::validation('富文本引用的附件不属于当前团队', [
                        'data-attachment-id' => ['附件 ID ' . $attachmentId . ' 无权使用'],
                    ]);
                }
                Db::table('attachment_links')->insert([
                    'owner_type' => $reference['owner_type'],
                    'owner_id' => $reference['owner_id'],
                    'attachment_id' => $attachmentId,
                    'position' => (int) $reference['position'] + (int) $index,
                    'created_at' => $now,
                ]);
            }
        }
    }

    public static function attachmentIdsFromHtml(string $html): array
    {
        if ($html === '' || !preg_match('/data-attachment-id/i', $html)) {
            return [];
        }
        preg_match_all('/data-attachment-id\s*=\s*(["\'])\s*(\d+)\s*\1/i', $html, $matches);
        $ids = [];
        foreach ($matches[2] ?? [] as $id) {
            $value = (int) $id;
            if ($value > 0 && !in_array($value, $ids, true)) {
                $ids[] = $value;
            }
        }

        return $ids;
    }

    private static function pushReferences(array &$references, string $ownerType, int $ownerId, string $html): void
    {
        $ids = self::attachmentIdsFromHtml($html);
        if ($ids === []) {
            return;
        }

        $seen = [];
        $position = 0;
        foreach ($references as $reference) {
            if ($reference['owner_type'] !== $ownerType || $reference['owner_id'] !== $ownerId) {
                continue;
            }
            foreach ($reference['attachment_ids'] as $attachmentId) {
                $seen[(int) $attachmentId] = true;
                $position++;
            }
        }
        $ids = array_values(array_filter($ids, static fn(int $id): bool => !isset($seen[$id])));
        if ($ids === []) {
            return;
        }

        $references[] = [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'attachment_ids' => $ids,
            'position' => $position,
        ];
    }

    /**
     * @param array<int, string> $allowedOwnerTypes
     * @param array<string, mixed> $claims
     */
    private static function issueSign(
        array $payload,
        int $teamId,
        array $allowedOwnerTypes,
        array $claims
    ): array {
        if ($teamId <= 0) {
            throw ApiException::authForbidden();
        }

        $ownerType = strtolower(trim((string) ($payload['owner_type'] ?? '')));
        if (!in_array($ownerType, $allowedOwnerTypes, true)) {
            throw ApiException::validation('owner_type 不合法', [
                'owner_type' => ['附件归属类型不受支持'],
            ]);
        }

        $ownerId = isset($payload['owner_id']) ? (int) $payload['owner_id'] : 0;
        if ($ownerId > 0 && $ownerType !== 'answer') {
            self::assertOwner($ownerType, $ownerId, $teamId);
        }

        $originalName = self::safeFileName((string) ($payload['original_name'] ?? ''));
        if ($originalName === '') {
            throw ApiException::validation('original_name 不能为空', [
                'original_name' => ['请提供文件名'],
            ]);
        }

        $mimeType = self::normalizeMime(strtolower(trim((string) ($payload['mime_type'] ?? ''))));
        if (!isset(self::EXTENSION_BY_MIME[$mimeType])) {
            throw ApiException::validation('文件类型不受支持', [
                'mime_type' => ['仅支持图片、PDF 与常见 Office 文档'],
            ]);
        }

        $size = (int) ($payload['size'] ?? 0);
        if ($size <= 0 || $size > self::MAX_SIZE) {
            throw ApiException::validation('文件大小不合法', [
                'size' => ['文件大小必须在 1 字节到 10MB 之间'],
            ]);
        }

        $key = sprintf(
            'team/%d/%s/%s.%s',
            $teamId,
            date('Ymd'),
            bin2hex(random_bytes(12)),
            self::EXTENSION_BY_MIME[$mimeType]
        );
        $expire = time() + self::TOKEN_TTL;
        $tokenPayload = array_merge([
            'key' => $key,
            'expire' => $expire,
            'size' => $size,
            'team_id' => $teamId,
        ], $claims);
        $token = self::encodePayloadToken($tokenPayload);

        return [
            'upload_url' => '/api/v1/uploads/callback',
            'key' => $key,
            'token' => $token,
            'expires_in' => self::TOKEN_TTL,
        ];
    }

    private static function assertAnswerImageMime(string $mime): void
    {
        $mime = self::normalizeMime(strtolower(trim($mime)));
        if (!str_starts_with($mime, 'image/') || !isset(self::EXTENSION_BY_MIME[$mime])) {
            throw ApiException::validation('答题图片格式不受支持', [
                'mime_type' => ['仅支持 PNG、JPG、GIF、WebP 图片'],
            ]);
        }
    }

    private static function assertAnswerAttachmentSlots(int $sessionId, int $questionId): void
    {
        $count = Db::table('attachment_links')
            ->where('owner_type', 'answer')
            ->where('owner_id', $sessionId)
            ->where('position', $questionId)
            ->count();
        if ($count >= self::MAX_ANSWER_FILES) {
            throw ApiException::validation('附件数量超过限制', [
                'file' => ['每道题最多上传 5 个附件'],
            ]);
        }
    }

    private static function cleanupAttachmentIfOrphan(int $attachmentId, int $teamId): void
    {
        if ($attachmentId <= 0) {
            return;
        }
        $referenced = Db::table('attachment_links')->where('attachment_id', $attachmentId)->count();
        if ($referenced > 0) {
            return;
        }
        $row = Db::table('attachments')
            ->where('id', $attachmentId)
            ->where('owner_type', 'team')
            ->where('owner_id', $teamId)
            ->find();
        if ($row === null) {
            return;
        }
        $attachment = is_array($row) ? $row : $row->toArray();
        $path = self::resolvePath((string) $attachment['path'], $teamId);
        Db::table('attachments')->where('id', $attachmentId)->delete();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function assertOwner(string $ownerType, int $ownerId, int $teamId): void
    {
        $exists = false;
        if ($ownerType === 'survey' || $ownerType === 'success_page') {
            $exists = Db::table('surveys')
                ->where('id', $ownerId)
                ->where('team_id', $teamId)
                ->whereNull('deleted_at')
                ->count() > 0;
        } elseif ($ownerType === 'question') {
            $exists = Db::table('questions')
                ->join('surveys', 'surveys.id=questions.survey_id')
                ->where('questions.id', $ownerId)
                ->where('surveys.team_id', $teamId)
                ->whereNull('surveys.deleted_at')
                ->count() > 0;
        } elseif ($ownerType === 'option') {
            $exists = Db::table('options')
                ->join('questions', 'questions.id=options.question_id')
                ->join('surveys', 'surveys.id=questions.survey_id')
                ->where('options.id', $ownerId)
                ->where('surveys.team_id', $teamId)
                ->whereNull('surveys.deleted_at')
                ->count() > 0;
        }

        if (!$exists) {
            throw ApiException::authForbidden();
        }
    }

    private static function findForTeam(int $id, int $teamId): array
    {
        $row = Db::table('attachments')
            ->where('id', $id)
            ->where('owner_type', 'team')
            ->where('owner_id', $teamId)
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function validKey(string $key, int $teamId): bool
    {
        if (!preg_match('/^team\/(\d+)\/(\d{8})\/([A-Za-z0-9_-]+)\.([a-z0-9]+)$/', $key, $matches)) {
            return false;
        }
        if ((int) $matches[1] !== $teamId) {
            return false;
        }
        if (!isset(self::MIME_BY_EXTENSION[$matches[4]])) {
            return false;
        }

        return true;
    }

    private static function resolvePath(string $key, int $teamId): string
    {
        if (!self::validKey($key, $teamId)) {
            throw ApiException::validation('附件路径不合法', ['path' => ['检测到非法路径']]);
        }

        $base = public_path() . 'uploads';
        $relative = str_replace('/', DIRECTORY_SEPARATOR, $key);
        $path = $base . DIRECTORY_SEPARATOR . $relative;
        if (!str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            throw ApiException::validation('附件路径不合法', ['path' => ['检测到目录穿越']]);
        }

        return $path;
    }

    private static function safeFileName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';

        return trim($name);
    }

    private static function normalizeMime(string $mime): string
    {
        return match ($mime) {
            'image/jpg', 'image/pjpeg' => 'image/jpeg',
            'application/x-pdf' => 'application/pdf',
            default => $mime,
        };
    }

    private static function detectMime(string $path, string $expected): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = self::normalizeMime(strtolower((string) $finfo->file($path)));

        if (str_starts_with($expected, 'image/')) {
            $info = @getimagesize($path);
            $actual = is_array($info) && isset($info['mime'])
                ? self::normalizeMime(strtolower((string) $info['mime']))
                : $detected;

            return $actual;
        }

        $handle = @fopen($path, 'rb');
        $header = $handle === false ? '' : (string) fread($handle, 8);
        if ($handle !== false) {
            fclose($handle);
        }

        if ($expected === 'application/pdf') {
            return str_starts_with($header, '%PDF-') && in_array($detected, [
                'application/pdf',
                'application/octet-stream',
            ], true) ? $expected : $detected;
        }

        if (in_array($expected, ['application/msword', 'application/vnd.ms-excel'], true)) {
            $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
            return str_starts_with($header, $ole) && in_array($detected, [
                'application/msword',
                'application/vnd.ms-excel',
                'application/octet-stream',
                'application/CDFV2',
            ], true) ? $expected : $detected;
        }

        if (in_array($expected, [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ], true)) {
            if (!str_starts_with($header, 'PK') || !in_array($detected, [
                'application/zip',
                'application/octet-stream',
                $expected,
            ], true)) {
                return $detected;
            }
            if (!self::isExpectedOoxml($path, $expected)) {
                return 'application/octet-stream';
            }

            return $expected;
        }

        return $detected;
    }

    private static function isExpectedOoxml(string $path, string $expected): bool
    {
        if (!class_exists(\ZipArchive::class)) {
            return true;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $types = $zip->getFromName('[Content_Types].xml');
        $zip->close();
        if (!is_string($types)) {
            return false;
        }
        if ($expected === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
            return str_contains($types, 'wordprocessingml') || str_contains($types, '/word/');
        }

        return str_contains($types, 'spreadsheetml') || str_contains($types, '/xl/');
    }

    private static function encodePayloadToken(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return $encoded . '.' . hash_hmac('sha256', $encoded, self::appKey());
    }

    private static function decodePayloadToken(string $token): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', $parts[0], self::appKey()), $parts[1])) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);

        return is_array($payload) ? $payload : null;
    }

    private static function decodeDownloadToken(string $token): ?array
    {
        return self::decodePayloadToken($token);
    }

    private static function consumeDownloadToken(string $token): void
    {
        $updated = Db::table('download_tokens')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('used_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s'))
            ->update(['used_at' => date('Y-m-d H:i:s')]);
        if ($updated !== 1) {
            throw ApiException::of('SIGNED_URL_USED', '附件链接已使用或已过期', 403);
        }
    }

    private static function appKey(): string
    {
        return (string) env('APP_KEY', 'change-me');
    }
}
