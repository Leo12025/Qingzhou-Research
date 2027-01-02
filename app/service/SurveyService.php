<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

final class SurveyService
{
    /** 实时生效或仅影响展示的设置，不触发短链轮换 */
    private const NON_SUBSTANTIVE_SETTINGS = [
        'start_at', 'end_at', 'access_type', 'access_password', 'captcha_enabled',
        'max_responses', 'per_ip_limit', 'per_device_limit', 'per_user_limit',
        'show_progress', 'allow_save_draft', 'collect_ip', 'allow_full_export',
        'success_text', 'redirect_url', 'theme',
    ];

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function assertDraftAllowed(array $draft, int $teamId): void
    {
        self::assertExamFeature((string) ($draft['type'] ?? ''), $teamId);
        self::assertExamQuestionsAllowed($draft, $teamId);
        self::assertSurveyThemeAllowed($draft, $teamId);
        self::assertLogicValid($draft);
    }

    private static function assertExamFeature(string $type, int $teamId): void
    {
        if ($type === 'exam') {
            AdvancedService::assertEnabled($teamId);
        }
    }

    private static function assertExamQuestionsAllowed(array $draft, int $teamId): void
    {
        if (AdvancedService::isEnabled($teamId)) {
            return;
        }
        $groups = $draft['groups'] ?? [];
        if (!is_array($groups)) {
            return;
        }
        foreach ($groups as $group) {
            $questions = is_array($group) ? ($group['questions'] ?? []) : [];
            if (!is_array($questions)) {
                continue;
            }
            foreach ($questions as $question) {
                $type = (string) (is_array($question) ? ($question['type'] ?? '') : '');
                if (QuestionTypeRegistry::isExamType($type)) {
                    throw ApiException::of('ADVANCED_DISABLED', '当前题型属于考试高级功能，请联系平台管理员开通', 403);
                }
            }
        }
    }

    private static function assertSurveyThemeAllowed(array $draft, int $teamId): void
    {
        if (AdvancedService::isEnabled($teamId)) {
            return;
        }
        $theme = is_array($draft['settings']['theme'] ?? null) ? $draft['settings']['theme'] : [];
        if ((int) ($theme['logo_attachment_id'] ?? 0) > 0) {
            throw ApiException::of('ADVANCED_DISABLED', '上传自定义 Logo 属于高级功能，请联系平台管理员开通', 403);
        }
    }

    public static function surveyTheme(int $surveyId): array
    {
        $row = Db::table('survey_settings')->where('survey_id', $surveyId)->find();
        if ($row === null) {
            return PlatformSettingsService::SURVEY_THEME_DEFAULTS;
        }
        $row = is_array($row) ? $row : $row->toArray();
        $theme = self::decode($row['theme_json'] ?? null);

        return is_array($theme) && $theme !== []
            ? array_merge(PlatformSettingsService::SURVEY_THEME_DEFAULTS, $theme)
            : PlatformSettingsService::SURVEY_THEME_DEFAULTS;
    }

    public static function create(array $payload, int $userId, int $teamId): array
    {
        if (!AccessService::teamRoleAtLeast($userId, $teamId, 'editor')) {
            throw ApiException::authForbidden();
        }
        $draft = DraftValidator::normalize($payload);
        self::assertExamFeature((string) $draft['type'], $teamId);
        self::assertExamQuestionsAllowed($draft, $teamId);
        self::assertSurveyThemeAllowed($draft, $teamId);
        $surveyId = Db::table('surveys')->insertGetId([
            'team_id' => $teamId,
            'creator_id' => $userId,
            'title' => $draft['title'],
            'description' => $draft['description'],
            'type' => $draft['type'],
            'status' => 'draft',
            'share_hash' => self::generateShareHash(),
            'draft_version_no' => 1,
            'response_count' => 0,
            'draft_json' => self::encode($draft),
            'created_at' => self::now(),
            'updated_at' => self::now(),
        ]);
        $surveyId = (int) $surveyId;

        Db::startTrans();
        try {
            $synced = self::syncStructured($surveyId, $draft);
            AttachmentService::syncLinks($synced, $surveyId, $teamId);
            Db::table('surveys')->where('id', $surveyId)->update([
                'draft_json' => self::encode($synced),
                'updated_at' => self::now(),
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        return self::detail($surveyId, $userId, $teamId);
    }

    public static function index(int $userId, int $teamId, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));

        $db = Db::table('surveys')
            ->where('team_id', $teamId)
            ->whereNull('deleted_at');

        if (isset($query['status']) && $query['status'] !== '') {
            $db->where('status', (string) $query['status']);
        }
        if (isset($query['type']) && $query['type'] !== '') {
            $db->where('type', (string) $query['type']);
        }
        if (isset($query['keyword']) && $query['keyword'] !== '') {
            $db->whereLike('title', '%' . $query['keyword'] . '%');
        }

        $total = (clone $db)->count();
        $rows = $db->order('id', 'desc')
            ->page($page, $perPage)
            ->select()
            ->toArray();

        $items = array_map(static function (array $row): array {
            $row['draft'] = self::decode($row['draft_json'] ?? null);
            unset($row['draft_json']);
            $row['share_url'] = '/s/' . $row['share_hash'];
            return $row;
        }, $rows);

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => $page * $perPage < $total,
        ];
    }

    public static function detail(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        $survey['draft'] = self::decode($survey['draft_json'] ?? null);
        OptionQuotaService::decorate($survey['draft']);
        $survey['share_url'] = '/s/' . $survey['share_hash'];
        unset($survey['draft_json']);

        return $survey;
    }

    public static function saveDraft(int $surveyId, array $payload, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }
        if (!in_array((string) $survey['status'], ['draft', 'collecting', 'paused'], true)) {
            throw ApiException::surveyStateConflict();
        }

        $clientRevision = (int) ($payload['revision'] ?? 0);
        $serverRevision = (int) ($survey['draft_version_no'] ?? 0);
        if ($clientRevision > 0 && $clientRevision !== $serverRevision) {
            throw ApiException::surveyStateConflict('草稿版本冲突，请刷新后重试');
        }

        $rawDraft = isset($payload['draft']) && is_array($payload['draft']) ? $payload['draft'] : $payload;
        $draft = DraftValidator::normalize($rawDraft);
        self::assertExamFeature((string) $draft['type'], $teamId);
        self::assertExamQuestionsAllowed($draft, $teamId);
        self::assertSurveyThemeAllowed($draft, $teamId);
        self::assertLogicValid($draft);

        $oldQuestionIds = Db::table('questions')->where('survey_id', $surveyId)->column('id');
        $oldOptionIds = Db::table('options')
            ->whereIn('question_id', $oldQuestionIds)
            ->column('id');

        Db::startTrans();
        try {
            $synced = self::syncStructured($surveyId, $draft);
            AttachmentService::syncLinks($synced, $surveyId, $teamId, $oldQuestionIds, $oldOptionIds);
            Db::table('surveys')->where('id', $surveyId)->update([
                'title' => $draft['title'],
                'description' => $draft['description'],
                'type' => $draft['type'],
                'draft_json' => self::encode($synced),
                'draft_version_no' => $serverRevision + 1,
                'updated_at' => self::now(),
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        return self::detail($surveyId, $userId, $teamId);
    }

    public static function publish(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }
        if ((string) $survey['status'] === 'pending') {
            throw ApiException::approvalRequired();
        }
        if (!in_array((string) $survey['status'], ['draft', 'paused', 'collecting', 'closed'], true)) {
            throw ApiException::surveyStateConflict('问卷当前状态不支持发布');
        }

        $draft = self::decode($survey['draft_json'] ?? null);
        self::assertExamFeature((string) ($survey['type'] ?? ($draft['type'] ?? '')), $teamId);
        self::assertExamQuestionsAllowed($draft, $teamId);
        self::assertSurveyThemeAllowed($draft, $teamId);
        self::assertLogicValid($draft);

        return self::publishSnapshot($survey, $userId);
    }

    public static function softDelete(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }

        $deletedAt = self::now();
        Db::table('surveys')->where('id', $surveyId)->update([
            'deleted_at' => $deletedAt,
            'updated_at' => $deletedAt,
        ]);

        return [
            'id' => $surveyId,
            'deleted' => true,
            'deleted_at' => $deletedAt,
        ];
    }

    public static function withdrawApproval(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }
        if ((string) $survey['status'] !== 'pending') {
            throw ApiException::surveyStateConflict('问卷当前没有待审批申请');
        }

        $approval = Db::table('approval_records')
            ->where('team_id', $teamId)
            ->where('survey_id', $surveyId)
            ->where('status', 'pending')
            ->order('id', 'desc')
            ->find();
        if ($approval === null) {
            throw ApiException::surveyStateConflict('问卷当前没有待审批申请');
        }

        $now = self::now();
        Db::startTrans();
        try {
            Db::table('approval_records')->where('id', (int) $approval['id'])->update([
                'status' => 'withdrawn',
                'decided_at' => $now,
            ]);
            Db::table('surveys')->where('id', $surveyId)->update([
                'status' => 'draft',
                'updated_at' => $now,
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        return self::detail($surveyId, $userId, $teamId);
    }

    public static function publishSnapshot(
        array $survey,
        int $userId,
        ?int $versionNo = null,
        ?string $changeLog = null
    ): array {
        Db::startTrans();
        try {
            self::applyPublication($survey, $userId, $versionNo, $changeLog);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        $surveyId = (int) $survey['id'];
        $versionId = 0;
        $publishedAt = null;
        try {
            $published = Db::table('surveys')
                ->where('id', $surveyId)
                ->field('current_version_id,published_at')
                ->find();
            $versionId = (int) ($published['current_version_id'] ?? 0);
            $publishedAt = $published['published_at'] ?? null;
            WebhookService::dispatch(
                'survey.published',
                (int) $survey['team_id'],
                $surveyId,
                'survey:' . $surveyId . ':published:' . $versionId,
                ['version_id' => $versionId, 'published_at' => $publishedAt]
            );
        } catch (Throwable $exception) {
            // Webhook 失败不回滚发布结果，失败记录已写入投递日志。
        }

        try {
            TrustChainService::ensureGenesis($surveyId, [
                'reason' => 'publication',
                'version_id' => $versionId,
                'published_at' => $publishedAt,
            ]);
        } catch (Throwable $exception) {
            // 可信链失败不回滚发布结果，可由后续补偿重建。
        }

        return self::detail($surveyId, $userId, (int) $survey['team_id']);
    }

    /**
     * 生成版本快照并切换问卷为收集中，调用方负责事务。
     */
    public static function applyPublication(
        array $survey,
        int $userId,
        ?int $versionNo = null,
        ?string $changeLog = null
    ): void {
        $surveyId = (int) $survey['id'];
        $draft = self::decode($survey['draft_json'] ?? null);
        if ($draft === []) {
            throw ApiException::validation('问卷草稿为空，不能发布');
        }
        self::assertLogicValid($draft);
        AttachmentService::syncLinks($draft, $surveyId, (int) $survey['team_id']);

        $nextVersion = $versionNo ?? ((int) Db::table('survey_versions')
            ->where('survey_id', $surveyId)
            ->max('version_no') + 1);
        $snapshot = $draft;
        $snapshot['version_no'] = $nextVersion;
        $snapshot['survey_id'] = $surveyId;
        $snapshot['published_at'] = self::now();

        $now = self::now();
        $versionId = Db::table('survey_versions')->insertGetId([
            'survey_id' => $surveyId,
            'version_no' => $nextVersion,
            'snapshot_json' => self::encode($snapshot),
            'change_log' => $changeLog ?? ('发布版本 ' . $nextVersion),
            'is_published' => 1,
            'created_by' => $userId,
            'created_at' => $now,
        ]);

        if ((string) ($survey['type'] ?? '') === 'exam') {
            ExamService::syncPaper($surveyId, (int) $survey['team_id'], $draft);
        }

        $shouldRotateHash = self::shouldRotateShareHash($surveyId, (int) ($survey['current_version_id'] ?? 0), $draft);

        $surveyUpdate = [
            'status' => 'collecting',
            'current_version_id' => $versionId,
            'published_at' => $now,
            'closed_at' => null,
            'updated_at' => $now,
        ];

        if ($shouldRotateHash) {
            $newShareHash = self::generateShareHash();
            $surveyUpdate['share_hash'] = $newShareHash;
            Db::table('survey_share_hashes')->where('survey_id', $surveyId)->update(['is_current' => 0]);
            Db::table('survey_share_hashes')->insert([
                'survey_id' => $surveyId,
                'share_hash' => $newShareHash,
                'version_id' => $versionId,
                'is_current' => 1,
                'created_at' => $now,
            ]);
        } else {
            $currentHashRow = Db::table('survey_share_hashes')
                ->where('survey_id', $surveyId)
                ->where('is_current', 1)
                ->find();
            if ($currentHashRow !== null) {
                Db::table('survey_share_hashes')
                    ->where('id', (int) $currentHashRow['id'])
                    ->update(['version_id' => $versionId]);
            } else {
                $current = Db::table('surveys')->where('id', $surveyId)->field('share_hash')->find();
                $shareHash = (string) ($current['share_hash'] ?? '');
                if ($shareHash === '') {
                    $shareHash = self::generateShareHash();
                    $surveyUpdate['share_hash'] = $shareHash;
                }
                Db::table('survey_share_hashes')->insert([
                    'survey_id' => $surveyId,
                    'share_hash' => $shareHash,
                    'version_id' => $versionId,
                    'is_current' => 1,
                    'created_at' => $now,
                ]);
            }
        }

        Db::table('surveys')->where('id', $surveyId)->update($surveyUpdate);
    }

    public static function publishPreview(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        $draft = self::decode($survey['draft_json'] ?? null);

        return [
            'share_link_will_change' => self::shouldRotateShareHash(
                $surveyId,
                (int) ($survey['current_version_id'] ?? 0),
                $draft
            ),
        ];
    }

    private static function shouldRotateShareHash(int $surveyId, int $versionId, array $draft): bool
    {
        $previousSnapshot = self::lastPublishedSnapshot($surveyId, $versionId);

        return $previousSnapshot !== []
            && self::canonicalSnapshot($draft) !== self::canonicalSnapshot($previousSnapshot);
    }

    private static function lastPublishedSnapshot(int $surveyId, int $versionId): array
    {
        $row = null;
        if ($versionId > 0) {
            $row = Db::table('survey_versions')
                ->where('id', $versionId)
                ->where('survey_id', $surveyId)
                ->where('is_published', 1)
                ->find();
        }
        if ($row === null) {
            $row = Db::table('survey_versions')
                ->where('survey_id', $surveyId)
                ->where('is_published', 1)
                ->order('version_no', 'desc')
                ->find();
        }

        return $row === null ? [] : self::decode($row['snapshot_json'] ?? null);
    }

    private static function canonicalSnapshot(array $snapshot): array
    {
        unset($snapshot['version_no'], $snapshot['survey_id'], $snapshot['published_at']);
        if (isset($snapshot['settings']) && is_array($snapshot['settings'])) {
            foreach (self::NON_SUBSTANTIVE_SETTINGS as $key) {
                unset($snapshot['settings'][$key]);
            }
            if ($snapshot['settings'] === []) {
                unset($snapshot['settings']);
            }
        }

        return self::canonicalArray($snapshot);
    }

    private static function canonicalArray(array $data): array
    {
        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::canonicalArray($value);
            }
        }

        return $data;
    }

    public static function snapshotForSurvey(int $surveyId, ?int $versionId = null): array
    {
        $row = null;
        if ($versionId !== null && $versionId > 0) {
            $row = Db::table('survey_versions')
                ->where('id', $versionId)
                ->where('survey_id', $surveyId)
                ->find();
        }
        if ($row === null) {
            $row = Db::table('surveys')->where('id', $surveyId)->find();
            if ($row === null) {
                return [];
            }
            $json = $row['draft_json'] ?? null;
        } else {
            $json = $row['snapshot_json'] ?? null;
        }

        $decoded = is_string($json) ? json_decode($json, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    public static function requestApproval(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }
        if ((string) $survey['status'] !== 'draft') {
            throw ApiException::surveyStateConflict('仅草稿状态可提交发布审批');
        }

        Db::startTrans();
        try {
            Db::table('approval_records')->insert([
                'team_id' => $teamId,
                'survey_id' => $surveyId,
                'target_version_no' => (int) ($survey['draft_version_no'] ?? 1) + 1,
                'applicant_id' => $userId,
                'status' => 'pending',
                'submitted_at' => self::now(),
                'created_at' => self::now(),
            ]);
            Db::table('surveys')->where('id', $surveyId)->update([
                'status' => 'pending',
                'updated_at' => self::now(),
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        return self::detail($surveyId, $userId, $teamId);
    }

    public static function pause(int $surveyId, int $userId, int $teamId): array
    {
        return self::changeStatus($surveyId, $userId, $teamId, 'collecting', 'paused');
    }

    public static function resume(int $surveyId, int $userId, int $teamId): array
    {
        return self::changeStatus($surveyId, $userId, $teamId, 'paused', 'collecting');
    }

    public static function close(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }
        if (!in_array((string) $survey['status'], ['collecting', 'paused'], true)) {
            throw ApiException::surveyStateConflict('仅收集中或已暂停的问卷可以结束');
        }

        Db::table('surveys')->where('id', $surveyId)->update([
            'status' => 'closed',
            'closed_at' => self::now(),
            'updated_at' => self::now(),
        ]);

        return self::detail($surveyId, $userId, $teamId);
    }

    public static function duplicate(int $surveyId, int $userId, int $teamId): array
    {
        if (!AccessService::teamRoleAtLeast($userId, $teamId, 'editor')) {
            throw ApiException::authForbidden();
        }
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        $draft = self::decode($survey['draft_json'] ?? null);
        $draft['title'] = ($draft['title'] ?? $survey['title']) . '（副本）';
        self::assertDraftAllowed($draft, $teamId);

        Db::startTrans();
        try {
            $newId = Db::table('surveys')->insertGetId([
                'team_id' => $teamId,
                'creator_id' => $userId,
                'title' => $draft['title'],
                'description' => $draft['description'] ?? null,
                'type' => $draft['type'] ?? 'survey',
                'status' => 'draft',
                'share_hash' => self::generateShareHash(),
                'draft_version_no' => 1,
                'response_count' => 0,
                'draft_json' => self::encode($draft),
                'created_at' => self::now(),
                'updated_at' => self::now(),
            ]);
            $newId = (int) $newId;
            $synced = self::syncStructured($newId, DraftValidator::normalize($draft));
            AttachmentService::syncLinks($synced, $newId, $teamId);
            Db::table('surveys')->where('id', $newId)->update([
                'draft_json' => self::encode($synced),
                'updated_at' => self::now(),
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        return self::detail($newId, $userId, $teamId);
    }

    public static function versions(int $surveyId, int $userId, int $teamId): array
    {
        self::findSurvey($surveyId, $userId, $teamId);

        return Db::table('survey_versions')
            ->field('id,version_no,change_log,is_published,created_by,created_at')
            ->where('survey_id', $surveyId)
            ->order('version_no', 'desc')
            ->select()
            ->toArray();
    }

    public static function channels(int $surveyId, int $userId, int $teamId): array
    {
        self::findSurvey($surveyId, $userId, $teamId);

        return Db::table('channels')
            ->field('id,code,name,type,extra_json,created_at')
            ->where('survey_id', $surveyId)
            ->order('id', 'desc')
            ->select()
            ->toArray();
    }

    public static function createChannel(int $surveyId, array $payload, int $userId, int $teamId): array
    {
        self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }

        $code = trim((string) ($payload['code'] ?? ''));
        $name = trim((string) ($payload['name'] ?? ''));
        if ($code === '' || $name === '') {
            throw ApiException::validation('渠道 code 与 name 不能为空', [
                'code' => $code === '' ? ['不能为空'] : [],
                'name' => $name === '' ? ['不能为空'] : [],
            ]);
        }

        $id = Db::table('channels')->insertGetId([
            'survey_id' => $surveyId,
            'code' => $code,
            'name' => $name,
            'type' => (string) ($payload['type'] ?? 'link'),
            'extra_json' => self::encode(is_array($payload['extra'] ?? null) ? $payload['extra'] : []),
            'created_at' => self::now(),
        ]);
        $id = (int) $id;

        $channel = Db::table('channels')->where('id', $id)->find();

        return is_array($channel) ? $channel : $channel->toArray();
    }

    public static function findByShareHash(string $hash): ?array
    {
        return self::resolveShareHash($hash)['survey'];
    }

    public static function resolveShareHash(string $hash): array
    {
        $row = Db::table('surveys')
            ->where('share_hash', $hash)
            ->whereNull('deleted_at')
            ->find();
        if ($row !== null) {
            $survey = self::toArray($row);
            return ['survey' => $survey, 'is_old' => false, 'new_hash' => (string) $survey['share_hash']];
        }

        $history = Db::table('survey_share_hashes')->where('share_hash', $hash)->find();
        if ($history === null) {
            return ['survey' => null, 'is_old' => false, 'new_hash' => ''];
        }

        $row = Db::table('surveys')
            ->where('id', (int) $history['survey_id'])
            ->whereNull('deleted_at')
            ->find();
        if ($row === null) {
            return ['survey' => null, 'is_old' => false, 'new_hash' => ''];
        }

        $survey = self::toArray($row);
        return ['survey' => $survey, 'is_old' => true, 'new_hash' => (string) $survey['share_hash']];
    }

    private static function changeStatus(
        int $surveyId,
        int $userId,
        int $teamId,
        string $from,
        string $to
    ): array {
        $survey = self::findSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }
        if ((string) $survey['status'] !== $from) {
            throw ApiException::surveyStateConflict('问卷当前状态不支持该操作');
        }

        Db::table('surveys')->where('id', $surveyId)->update([
            'status' => $to,
            'updated_at' => self::now(),
        ]);

        return self::detail($surveyId, $userId, $teamId);
    }

    private static function findSurvey(int $surveyId, int $userId, int $teamId): array
    {
        $row = Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find();

        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return self::toArray($row);
    }

    private static function syncStructured(int $surveyId, array $draft): array
    {
        $oldGroupIds = Db::table('question_groups')->where('survey_id', $surveyId)->column('id');
        $oldQuestionIds = Db::table('questions')->where('survey_id', $surveyId)->column('id');
        $oldOptionIds = Db::table('options')
            ->whereIn('question_id', $oldQuestionIds)
            ->column('id');
        $oldQuotaUsed = $oldOptionIds !== []
            ? Db::table('options')->whereIn('id', $oldOptionIds)->column('quota_used', 'id')
            : [];
        $oldQuota = $oldOptionIds !== []
            ? Db::table('options')->whereIn('id', $oldOptionIds)->column('quota', 'id')
            : [];
        $oldLogicIds = Db::table('logic_rules')->where('survey_id', $surveyId)->column('id');

        Db::table('logic_rules')->where('survey_id', $surveyId)->delete();
        Db::table('options')->whereIn('id', $oldOptionIds)->delete();
        Db::table('questions')->where('survey_id', $surveyId)->delete();
        Db::table('question_groups')->where('survey_id', $surveyId)->delete();
        Db::table('survey_settings')->where('survey_id', $surveyId)->delete();

        $backfillOptionIds = [];
        foreach ($draft['groups'] as $groupIndex => &$group) {
            $groupId = self::reuseId($group['db_id'] ?? null, $oldGroupIds);
            if ($groupId === null) {
                $groupId = Db::table('question_groups')->insertGetId([
                    'survey_id' => $surveyId,
                    'title' => $group['title'],
                    'description' => $group['description'],
                    'sort_order' => (int) ($group['sort_order'] ?? $groupIndex),
                ]);
            } else {
                Db::table('question_groups')->insert([
                    'id' => $groupId,
                    'survey_id' => $surveyId,
                    'title' => $group['title'],
                    'description' => $group['description'],
                    'sort_order' => (int) ($group['sort_order'] ?? $groupIndex),
                ]);
            }
            $group['db_id'] = (int) $groupId;

            foreach ($group['questions'] as $questionIndex => &$question) {
                $questionId = self::reuseId($question['db_id'] ?? null, $oldQuestionIds);
                $data = [
                    'survey_id' => $surveyId,
                    'group_id' => $groupId,
                    'type' => $question['type'],
                    'title' => $question['title'],
                    'description' => $question['description'],
                    'is_required' => $question['required'] ? 1 : 0,
                    'sort_order' => (int) ($question['sort_order'] ?? $questionIndex),
                    'settings_json' => self::encode($question['settings'] ?? []),
                ];
                if ($questionId === null) {
                    $questionId = Db::table('questions')->insertGetId($data);
                } else {
                    Db::table('questions')->insert(array_merge(['id' => $questionId], $data));
                }
                $question['db_id'] = (int) $questionId;

                foreach ($question['options'] as $optionIndex => &$option) {
                    $optionId = self::reuseId($option['db_id'] ?? null, $oldOptionIds);
                    $optionData = [
                        'question_id' => $questionId,
                        'code' => $option['code'],
                        'label' => $option['label'],
                        'sort_order' => (int) ($option['sort_order'] ?? $optionIndex),
                        'is_exclusive' => $option['is_exclusive'] ? 1 : 0,
                        'is_other' => $option['is_other'] ? 1 : 0,
                        'score' => $option['score'],
                        'quota' => $option['quota'] ?? null,
                        'quota_used' => $optionId !== null ? (int) ($oldQuotaUsed[$optionId] ?? 0) : 0,
                    ];
                    if ($optionId === null) {
                        $optionId = Db::table('options')->insertGetId($optionData);
                    } else {
                        Db::table('options')->insert(array_merge(['id' => $optionId], $optionData));
                        if (($oldQuota[$optionId] ?? null) === null && ($option['quota'] ?? null) > 0) {
                            $backfillOptionIds[] = (int) $optionId;
                        }
                    }
                    $option['db_id'] = (int) $optionId;
                }
                unset($option);
            }
            unset($question);
        }
        unset($group);

        if ($backfillOptionIds !== []) {
            OptionQuotaService::backfillUsed($backfillOptionIds, $surveyId);
        }

        foreach ($draft['logic'] as $index => &$rule) {
            if (!is_array($rule)) {
                continue;
            }
            $ruleId = self::reuseId($rule['db_id'] ?? null, $oldLogicIds);
            $ruleData = [
                'survey_id' => $surveyId,
                'name' => $rule['name'] ?? null,
                'priority' => (int) ($rule['priority'] ?? 100 + $index),
                'conditions_json' => self::encode($rule['conditions'] ?? []),
                'actions_json' => self::encode($rule['actions'] ?? []),
                'enabled' => ($rule['enabled'] ?? true) ? 1 : 0,
                'created_at' => self::now(),
                'updated_at' => self::now(),
            ];
            if ($ruleId === null) {
                $ruleId = Db::table('logic_rules')->insertGetId($ruleData);
            } else {
                Db::table('logic_rules')->insert(array_merge(['id' => $ruleId], $ruleData));
            }
            $rule['db_id'] = (int) $ruleId;
        }
        unset($rule);

        self::syncSettings($surveyId, $draft['settings'] ?? []);

        return $draft;
    }

    private static function syncSettings(int $surveyId, array $settings): void
    {
        $password = $settings['access_password'] ?? null;
        if (is_string($password) && $password !== '' && password_get_info($password)['algo'] === 0) {
            $password = password_hash($password, PASSWORD_DEFAULT);
        }

        Db::table('survey_settings')->insert([
            'survey_id' => $surveyId,
            'start_at' => $settings['start_at'] ?? null,
            'end_at' => $settings['end_at'] ?? null,
            'access_type' => (string) ($settings['access_type'] ?? 'public'),
            'access_password' => $password,
            'captcha_enabled' => ($settings['captcha_enabled'] ?? false) ? 1 : 0,
            'max_responses' => $settings['max_responses'] ?? null,
            'per_ip_limit' => $settings['per_ip_limit'] ?? null,
            'per_device_limit' => $settings['per_device_limit'] ?? null,
            'per_user_limit' => $settings['per_user_limit'] ?? null,
            'show_progress' => ($settings['show_progress'] ?? true) ? 1 : 0,
            'allow_save_draft' => ($settings['allow_save_draft'] ?? true) ? 1 : 0,
            'collect_ip' => ($settings['collect_ip'] ?? false) ? 1 : 0,
            'allow_full_export' => ($settings['allow_full_export'] ?? false) ? 1 : 0,
            'success_text' => $settings['success_text'] ?? null,
            'redirect_url' => $settings['redirect_url'] ?? null,
            'theme_json' => self::encode(is_array($settings['theme'] ?? null) ? $settings['theme'] : []),
        ]);
    }

    private static function reuseId(mixed $candidate, array $existingIds): ?int
    {
        $id = (int) $candidate;
        if ($id > 0 && in_array($id, $existingIds, true)) {
            return $id;
        }

        return null;
    }

    private static function assertLogicValid(array $draft): void
    {
        $result = LogicValidator::validate($draft);
        if ($result['errors'] !== []) {
            throw ApiException::validation('逻辑规则校验失败', ['logic' => $result['errors']]);
        }
    }

    private static function generateShareHash(): string
    {
        do {
            $hash = bin2hex(random_bytes(6));
        } while (Db::table('surveys')->where('share_hash', $hash)->find() !== null
            || Db::table('survey_share_hashes')->where('share_hash', $hash)->find() !== null);

        return $hash;
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function decode(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    private static function toArray(mixed $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return is_array($row) ? $row : $row->toArray();
    }
}
