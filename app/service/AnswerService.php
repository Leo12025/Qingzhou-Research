<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use think\file\UploadedFile;
use Throwable;

final class AnswerService
{
    public static function link(string $hash): array
    {
        $resolved = SurveyService::resolveShareHash($hash);
        $survey = $resolved['survey'];
        if ($survey === null) {
            throw ApiException::shareHashNotFound();
        }
        AdvancedService::assertAnsweringAllowed($survey);
        if ($resolved['is_old']) {
            return [
                'updated' => true,
                'new_share_url' => '/s/' . $resolved['new_hash'],
                'message' => '问卷已更新，请使用新链接继续填写',
            ];
        }
        if ((string) $survey['status'] !== 'collecting') {
            throw ApiException::shareHashNotFound();
        }

        $surveyId = (int) $survey['id'];
        $snapshot = self::snapshot($surveyId, (int) ($survey['current_version_id'] ?? 0));
        $theme = PlatformSettingsService::teamAnswerTheme((int) $survey['team_id']);
        foreach (SurveyService::surveyTheme($surveyId) as $key => $value) {
            if ($value !== '' && $value !== null && $value !== 0) {
                $theme[$key] = $value;
            }
        }
        $logoId = (int) ($theme['logo_attachment_id'] ?? 0);
        if ($logoId > 0) {
            try {
                $signed = AttachmentService::signedUrlForAttachment($logoId);
                $theme['logo_url'] = (string) ($signed['url'] ?? '');
            } catch (Throwable $exception) {
                $theme['logo_url'] = '';
            }
        }

        return [
            'survey_id' => $surveyId,
            'title' => (string) $survey['title'],
            'description' => $survey['description'],
            'type' => (string) $survey['type'],
            'version_id' => (int) ($survey['current_version_id'] ?? 0),
            'version_no' => $snapshot['version_no'] ?? null,
            'settings' => self::sanitizeSettings($snapshot['settings'] ?? [], $surveyId),
            'answer_theme' => $theme,
            'requires_password' => (string) (self::settings($surveyId)['access_password'] ?? '') !== '',
            'question_count' => count(AnswerValidator::questionMap($snapshot)),
        ];
    }

    public static function createSession(string $hash, array $payload, array $context): array
    {
        $link = self::link($hash);
        if (!empty($link['updated'])) {
            throw ApiException::of('SHARE_HASH_UPDATED', (string) ($link['message'] ?? '问卷已更新，请使用新链接填写'), 409);
        }
        $survey = SurveyService::findByShareHash($hash);
        if ($survey === null) {
            throw ApiException::shareHashNotFound();
        }
        $surveyId = (int) $survey['id'];
        self::assertAccessAllowed($survey, self::settings($surveyId), $payload, $context);

        $token = bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + 7200);

        $channelId = self::resolveChannelId($surveyId, $payload['ch'] ?? null);
        $invitationId = self::resolveInvitationId($surveyId, $payload['invitation_token'] ?? null);
        $sessionData = [
            'survey_id' => $surveyId,
            'version_id' => (int) $link['version_id'],
            'channel_id' => $channelId,
            'invitation_id' => $invitationId,
            'respondent_id' => isset($payload['respondent_id']) ? (int) $payload['respondent_id'] : null,
            'token' => $token,
            'ip' => $context['ip'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'device_fingerprint' => $context['device_fingerprint'] ?? null,
            'trusted_identity' => $context['trusted_identity'] ?? null,
            'status' => 'in_progress',
            'started_at' => $now,
            'updated_at' => $now,
            'expires_at' => $expiresAt,
        ];

        $exam = null;
        Db::startTrans();
        try {
            $sessionId = (int) Db::table('answer_sessions')->insertGetId($sessionData);
            if ((string) ($survey['type'] ?? '') === 'exam') {
                $exam = ExamService::startAttempt($survey, $link, array_merge($context, [
                    'session_id' => $sessionId,
                    'user_id' => (int) ($sessionData['respondent_id'] ?? 0),
                    'device_fingerprint' => $sessionData['device_fingerprint'] ?? null,
                    'trusted_identity' => $sessionData['trusted_identity'] ?? null,
                ]));
                if (!empty($exam['deadline_at'])) {
                    $expiresAt = (string) $exam['deadline_at'];
                    Db::table('answer_sessions')->where('id', $sessionId)->update([
                        'expires_at' => $expiresAt,
                    ]);
                }
            }
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        return [
            'session_token' => $token,
            'survey_id' => $surveyId,
            'version_id' => (int) $link['version_id'],
            'expires_at' => $expiresAt,
            'exam' => $exam,
        ];
    }

    public static function questions(string $token): array
    {
        $session = self::requireSession($token);
        $surveyId = (int) $session['survey_id'];
        $snapshot = self::snapshot($surveyId, (int) $session['version_id']);
        $logic = LogicEvaluator::evaluate($snapshot, self::rawDraftAnswers((int) $session['id']));
        $examApplied = ExamService::applyQuestions($token, $session, $snapshot);

        $settings = self::sanitizeSettings($snapshot['settings'] ?? [], $surveyId);
        if (isset($examApplied['settings']) && is_array($examApplied['settings'])) {
            $settings = array_replace_recursive($settings, $examApplied['settings']);
        }

        $response = [
            'survey_id' => $surveyId,
            'version_id' => (int) $session['version_id'],
            'version_no' => $snapshot['version_no'] ?? null,
            'groups' => $examApplied['groups'] ?? ($snapshot['groups'] ?? []),
            'logic' => $snapshot['logic'] ?? [],
            'settings' => $settings,
            'visible_question_codes' => $logic['visible_question_codes'],
            'hidden_question_codes' => $logic['hidden_question_codes'],
            'hidden_option_codes' => $logic['hidden_option_codes'],
        ];
        if (isset($examApplied['exam'])) {
            $response['exam'] = $examApplied['exam'];
        }
        OptionQuotaService::decorate($response);

        return $response;
    }

    public static function attachmentSignedUrl(string $token, int $attachmentId): array
    {
        $session = self::requireSession($token, true);
        $teamId = (int) ($session['team_id'] ?? 0);
        $snapshot = self::snapshot((int) $session['survey_id'], (int) $session['version_id']);
        $allowedIds = [];
        self::collectAttachmentIds($snapshot, $allowedIds);
        foreach (AttachmentService::answerAttachmentMap((int) $session['id'], $teamId) as $id => $questionId) {
            $allowedIds[$id] = true;
        }
        if (!isset($allowedIds[$attachmentId])) {
            throw ApiException::authForbidden();
        }

        $attachment = Db::table('attachments')
            ->where('id', $attachmentId)
            ->where('owner_type', 'team')
            ->where('owner_id', $teamId)
            ->find();
        if ($attachment === null) {
            throw ApiException::authForbidden();
        }

        return AttachmentService::signedUrlForAttachment($attachmentId);
    }

    public static function uploadSign(string $token, array $payload): array
    {
        $session = self::requireSession($token);
        $question = self::answerAttachmentQuestion($session, (string) ($payload['question_code'] ?? ''));
        $code = strtoupper(trim((string) ($question['code'] ?? '')));

        return AttachmentService::signForAnswer(
            $payload,
            (int) ($session['team_id'] ?? 0),
            $token,
            (int) $session['id'],
            (int) ($question['db_id'] ?? 0),
            $code
        );
    }

    public static function uploadCallback(string $token, array $payload, UploadedFile $file): array
    {
        $session = self::requireSession($token);
        $question = self::answerAttachmentQuestion($session, (string) ($payload['question_code'] ?? ''));
        $code = strtoupper(trim((string) ($question['code'] ?? '')));

        return AttachmentService::callbackForAnswer(
            $payload,
            $file,
            (int) ($session['team_id'] ?? 0),
            (int) $session['id'],
            (int) ($question['db_id'] ?? 0),
            $code
        );
    }

    private static function answerAttachmentQuestion(array $session, string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            throw ApiException::validation('缺少题目编号', ['question_code' => ['请重新上传']]);
        }
        $snapshot = self::snapshot((int) $session['survey_id'], (int) $session['version_id']);
        $questions = AnswerValidator::questionMap($snapshot);
        $question = $questions[$code] ?? null;
        if ($question === null || ($question['type'] ?? '') !== 'rich_text') {
            throw ApiException::validation('该题不支持上传附件', [
                'question_code' => ['仅富文本题支持图片上传'],
            ]);
        }
        if ((int) ($question['db_id'] ?? 0) <= 0) {
            throw ApiException::validation('题目缺少数据库 ID，请重新发布问卷');
        }

        return $question;
    }

    public static function draftAnswers(string $token): array
    {
        $session = self::requireSession($token);
        return self::formatDraftAnswers(self::rawDraftAnswers((int) $session['id']));
    }

    public static function saveAnswers(string $token, array $answers): array
    {
        $session = self::requireSession($token);
        $surveyId = (int) $session['survey_id'];
        $snapshot = self::snapshot($surveyId, (int) $session['version_id']);
        [$answers, $hiddenCodes, $logic] = self::applyLogic($session, $snapshot, $answers);
        $context = [
            'team_id' => (int) ($session['team_id'] ?? 0),
            'session_id' => (int) $session['id'],
        ];
        $validated = AnswerValidator::validate($snapshot, $answers, true, $hiddenCodes, $context);

        foreach ($validated as $answer) {
            $questionId = (int) $answer['question_id'];
            if ($questionId <= 0) {
                throw ApiException::validation('题目缺少数据库 ID，请重新发布问卷');
            }

            $stored = self::prepareAnswer($answer, $surveyId, (int) $session['id']);
            $existing = Db::table('answers')
                ->where('session_id', (int) $session['id'])
                ->where('question_id', $questionId)
                ->find();

            if ($existing === null) {
                Db::table('answers')->insert($stored);
            } else {
                Db::table('answers')->where('id', (int) $existing['id'])->update($stored);
            }
        }

        AttachmentService::syncAnswerLinks(
            (int) $session['id'],
            $context['team_id'],
            self::richAttachmentMap($validated)
        );
        Db::table('answer_sessions')->where('id', (int) $session['id'])->update([
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'saved' => count($validated),
            'visible_question_codes' => $logic['visible_question_codes'],
            'hidden_question_codes' => $logic['hidden_question_codes'],
            'hidden_option_codes' => $logic['hidden_option_codes'],
        ];
    }

    public static function submit(string $token, array $answers, string $idempotencyKey, array $context): array
    {
        if ($idempotencyKey === '') {
            throw ApiException::validation('提交答卷必须携带 Idempotency-Key', [
                'idempotency_key' => ['不能为空'],
            ]);
        }

        $session = self::requireSession($token, true, false, true);
        if ((string) $session['status'] === 'submitted') {
            return self::result($token);
        }

        $surveyId = (int) $session['survey_id'];
        $snapshot = self::snapshot($surveyId, (int) $session['version_id']);
        $validationSnapshot = $snapshot;
        if ((string) ($session['survey_type'] ?? '') === 'exam') {
            $examApplied = ExamService::applyQuestions($token, $session, $snapshot);
            if (isset($examApplied['groups']) && is_array($examApplied['groups'])) {
                $validationSnapshot['groups'] = $examApplied['groups'];
            }
        }
        [$answers, $hiddenCodes] = self::applyLogic($session, $validationSnapshot, $answers);
        $context = array_merge($context, [
            'team_id' => (int) ($session['team_id'] ?? 0),
            'session_id' => (int) $session['id'],
        ]);
        $validated = AnswerValidator::validate($validationSnapshot, $answers, false, $hiddenCodes, $context);
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            OptionQuotaService::reserve($validationSnapshot, $validated);
            $recordId = Db::table('answer_records')->insertGetId([
                'survey_id' => $surveyId,
                'version_id' => (int) $session['version_id'],
                'session_id' => (int) $session['id'],
                'channel_id' => $session['channel_id'],
                'invitation_id' => $session['invitation_id'],
                'respondent_id' => $session['respondent_id'],
                'ip' => $context['ip'] ?? $session['ip'],
                'region_json' => self::encode(is_array($context['region'] ?? null) ? $context['region'] : []),
                'duration_sec' => max(0, strtotime($now) - strtotime((string) $session['started_at'])),
                'status' => 'valid',
                'idempotency_key' => $idempotencyKey,
                'submitted_at' => $now,
            ]);

            foreach ($validated as $answer) {
                $questionId = (int) ($answer['question_id'] ?? 0);
                if ($questionId <= 0) {
                    throw ApiException::validation('题目缺少数据库 ID，请重新发布问卷');
                }

                $stored = self::prepareAnswer($answer, $surveyId, (int) $session['id']);
                $stored['record_id'] = $recordId;
                $existing = Db::table('answers')
                    ->where('session_id', (int) $session['id'])
                    ->where('question_id', $questionId)
                    ->where('record_id', 0)
                    ->find();
                if ($existing === null) {
                    Db::table('answers')->insert($stored);
                } else {
                    Db::table('answers')->where('id', (int) $existing['id'])->update($stored);
                }
            }

            AttachmentService::syncAnswerLinks(
                (int) $session['id'],
                $context['team_id'],
                self::richAttachmentMap($validated)
            );
            if ((string) ($session['survey_type'] ?? '') === 'exam') {
                ExamService::grade($token, $session, $validationSnapshot, $validated, (int) $recordId);
            }
            Db::table('answer_sessions')->where('id', (int) $session['id'])->update([
                'status' => 'submitted',
                'updated_at' => $now,
            ]);

            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            $existing = Db::table('answer_records')
                ->where('idempotency_key', $idempotencyKey)
                ->where('session_id', (int) $session['id'])
                ->find();
            if ($existing === null) {
                $other = Db::table('answer_records')->where('idempotency_key', $idempotencyKey)->find();
                if ($other !== null) {
                    throw ApiException::idempotencyConflict();
                }
                throw $exception;
            }
            return self::result($token);
        }

        // 统计聚合在提交事务完成后回写，失败不影响答卷与考试判分结果。
        try {
            SurveyStatsService::incrementAggregates($surveyId, (int) $recordId, $validated);
        } catch (Throwable $exception) {
            // 聚合失败由后续补偿或实时查询兜底。
        }

        try {
            WebhookService::dispatch(
                'answer.submitted',
                (int) ($session['team_id'] ?? 0),
                $surveyId,
                'answer:' . (int) $recordId . ':submitted',
                ['record_id' => (int) $recordId, 'submitted_at' => $now]
            );
        } catch (Throwable $exception) {
            // Webhook 失败不回滚答卷提交，失败记录已写入投递日志。
        }

        try {
            TrustChainService::appendAnswer($surveyId, (int) $recordId, [
                'submitted_at' => $now,
                'status' => 'valid',
                'channel_id' => isset($session['channel_id']) ? (int) $session['channel_id'] : null,
            ]);
        } catch (Throwable $exception) {
            // 可信链失败不回滚答卷提交，可由后续补偿重建。
        }

        return self::result($token);
    }

    public static function result(string $token): array
    {
        $session = self::requireSession($token, false, true, true);
        if ((string) $session['status'] !== 'submitted') {
            throw ApiException::surveyStateConflict('答卷尚未提交');
        }

        $record = Db::table('answer_records')->where('session_id', (int) $session['id'])->find();
        if ($record === null) {
            throw ApiException::surveyStateConflict('答卷记录不存在');
        }

        $scoreRow = Db::table('answers')
            ->where('record_id', (int) $record['id'])
            ->field('SUM(score) AS total, COUNT(score) AS counted')
            ->find();
        $score = $scoreRow !== null && (int) $scoreRow['counted'] > 0
            ? (float) $scoreRow['total']
            : null;

        $base = [
            'record_id' => (int) $record['id'],
            'survey_id' => (int) $record['survey_id'],
            'status' => (string) $record['status'],
            'submitted_at' => $record['submitted_at'],
            'score' => $score,
        ];
        if ((string) ($session['survey_type'] ?? '') === 'exam') {
            return ExamService::result(
                $token,
                $session,
                is_array($record) ? $record : $record->toArray(),
                $base
            );
        }

        return $base;
    }

    private static function requireSession(
        string $token,
        bool $allowSubmitted = false,
        bool $requireSubmitted = false,
        bool $autoFinalize = false
    ): array {
        $row = Db::table('answer_sessions')
            ->join('surveys', 'surveys.id=answer_sessions.survey_id')
            ->field('answer_sessions.*, surveys.team_id AS team_id, surveys.type AS survey_type')
            ->where('answer_sessions.token', $token)
            ->whereNull('surveys.deleted_at')
            ->find();
        if ($row === null) {
            throw ApiException::shareHashNotFound();
        }

        $session = is_array($row) ? $row : $row->toArray();
        $submitted = (string) ($session['status'] ?? '') === 'submitted';
        if (!$submitted) {
            AdvancedService::assertAnsweringAllowed($session);
        }
        if (!$submitted && !empty($session['expires_at'])
            && strtotime((string) $session['expires_at']) <= time()) {
            if ($autoFinalize && (string) ($session['survey_type'] ?? '') === 'exam') {
                ExamService::finalizeExpiredAttempt($token, $session);
                $reloaded = Db::table('answer_sessions')
                    ->join('surveys', 'surveys.id=answer_sessions.survey_id')
                    ->field('answer_sessions.*, surveys.team_id AS team_id, surveys.type AS survey_type')
                    ->where('answer_sessions.token', $token)
                    ->whereNull('surveys.deleted_at')
                    ->find();
                if ($reloaded !== null) {
                    $session = is_array($reloaded) ? $reloaded : $reloaded->toArray();
                    $submitted = (string) ($session['status'] ?? '') === 'submitted';
                }
            }
            if (!$submitted) {
                throw ApiException::of('SESSION_EXPIRED', '答题会话已过期，请重新开始', 410);
            }
        }

        if ($submitted && !$allowSubmitted && !$requireSubmitted) {
            throw ApiException::surveyStateConflict('答卷已提交');
        }
        if (!$submitted && $requireSubmitted) {
            throw ApiException::surveyStateConflict('答卷尚未提交');
        }

        return $session;
    }

    private static function snapshot(int $surveyId, int $versionId): array
    {
        return SurveyService::snapshotForSurvey($surveyId, $versionId);
    }

    private static function collectAttachmentIds(mixed $value, array &$ids): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collectAttachmentIds($item, $ids);
            }
            return;
        }
        if (!is_string($value) || !str_contains($value, 'data-attachment-id')) {
            return;
        }
        foreach (AttachmentService::attachmentIdsFromHtml($value) as $id) {
            $ids[$id] = true;
        }
    }

    /**
     * @return array<int, array<int, int>>
     */
    private static function richAttachmentMap(array $validated): array
    {
        $map = [];
        foreach ($validated as $answer) {
            if (($answer['question_type'] ?? '') !== 'rich_text') {
                continue;
            }
            $questionId = (int) ($answer['question_id'] ?? 0);
            $json = $answer['answer_json'] ?? [];
            $html = is_array($json) ? (string) ($json['text'] ?? '') : '';
            $ids = AttachmentService::attachmentIdsFromHtml($html);
            if ($questionId > 0 && $ids !== []) {
                $map[$questionId] = $ids;
            }
        }

        return $map;
    }

    private static function settings(int $surveyId): array
    {
        $row = Db::table('survey_settings')->where('survey_id', $surveyId)->find();
        return $row === null ? [] : (is_array($row) ? $row : $row->toArray());
    }

    private static function sanitizeSettings(array $settings, int $surveyId): array
    {
        $hasPassword = (string) (self::settings($surveyId)['access_password'] ?? '') !== '';
        unset($settings['access_password']);
        $settings['requires_password'] = $hasPassword;

        return $settings;
    }

    private static function assertAccessAllowed(array $survey, array $settings, array $payload, array $context): void
    {
        $now = time();
        if (!empty($settings['start_at']) && $now < (int) strtotime((string) $settings['start_at'])) {
            throw ApiException::validation('问卷尚未开放');
        }
        if (!empty($settings['end_at']) && $now > (int) strtotime((string) $settings['end_at'])) {
            throw ApiException::validation('问卷已结束');
        }

        $password = (string) ($settings['access_password'] ?? '');
        if ($password !== '') {
            $provided = trim((string) ($payload['access_password'] ?? ''));
            if ($provided === '' || !self::verifyPassword($provided, $password)) {
                throw ApiException::validation('访问密码错误');
            }
        }

        $surveyId = (int) $survey['id'];
        $teamId = (int) $survey['team_id'];
        $maxResponses = (int) ($settings['max_responses'] ?? 0);
        if ($maxResponses > 0) {
            $count = Db::table('answer_records')
                ->join('surveys', 'surveys.id=answer_records.survey_id')
                ->where('surveys.team_id', $teamId)
                ->where('surveys.id', $surveyId)
                ->where('answer_records.status', 'valid')
                ->count();
            if ($count >= $maxResponses) {
                throw ApiException::rateLimited('答卷数量已达上限');
            }
        }

        $perIpLimit = (int) ($settings['per_ip_limit'] ?? 0);
        $ip = trim((string) ($context['ip'] ?? ''));
        if ($perIpLimit > 0 && $ip !== '') {
            $count = Db::table('answer_records')
                ->join('surveys', 'surveys.id=answer_records.survey_id')
                ->where('surveys.team_id', $teamId)
                ->where('surveys.id', $surveyId)
                ->where('answer_records.ip', $ip)
                ->count();
            if ($count >= $perIpLimit) {
                throw ApiException::rateLimited('当前 IP 答卷数量已达上限');
            }
        }

        $perDeviceLimit = (int) ($settings['per_device_limit'] ?? 0);
        $fingerprint = trim((string) ($context['device_fingerprint'] ?? ''));
        if ($perDeviceLimit > 0 && $fingerprint !== '') {
            $count = Db::table('answer_records')
                ->join('answer_sessions', 'answer_sessions.id=answer_records.session_id')
                ->join('surveys', 'surveys.id=answer_records.survey_id')
                ->where('surveys.team_id', $teamId)
                ->where('surveys.id', $surveyId)
                ->where('answer_sessions.device_fingerprint', $fingerprint)
                ->count();
            if ($count >= $perDeviceLimit) {
                throw ApiException::rateLimited('当前设备答卷数量已达上限');
            }
        }

        $perUserLimit = (int) ($settings['per_user_limit'] ?? 0);
        $respondentId = (int) ($payload['respondent_id'] ?? 0);
        if ($perUserLimit > 0 && $respondentId > 0) {
            $count = Db::table('answer_records')
                ->join('surveys', 'surveys.id=answer_records.survey_id')
                ->where('surveys.team_id', $teamId)
                ->where('surveys.id', $surveyId)
                ->where('answer_records.respondent_id', $respondentId)
                ->count();
            if ($count >= $perUserLimit) {
                throw ApiException::rateLimited('当前用户答卷数量已达上限');
            }
        }
    }

    private static function verifyPassword(string $plain, string $stored): bool
    {
        if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon2')) {
            return password_verify($plain, $stored);
        }

        return hash_equals($stored, $plain);
    }

    /**
     * @return array{0: array, 1: array, 2: array}
     */
    private static function applyLogic(array $session, array $snapshot, array $answers): array
    {
        $contextMap = [];
        foreach (self::rawDraftAnswers((int) $session['id']) as $answer) {
            $code = strtoupper(trim((string) ($answer['question_code'] ?? '')));
            if ($code !== '') {
                $contextMap[$code] = $answer;
            }
        }
        foreach ($answers as $answer) {
            if (!is_array($answer)) {
                continue;
            }
            $code = strtoupper(trim((string) ($answer['question_code'] ?? '')));
            if ($code !== '') {
                $contextMap[$code] = $answer;
            }
        }

        $logic = LogicEvaluator::evaluate($snapshot, array_values($contextMap));
        $hidden = $logic['hidden_question_codes'];
        $filtered = LogicEvaluator::filterAnswers($answers, $logic);

        if ($hidden !== []) {
            Db::table('answers')
                ->where('session_id', (int) $session['id'])
                ->where('record_id', 0)
                ->whereIn('question_code', $hidden)
                ->delete();
        }

        return [$filtered, $hidden, $logic];
    }

    private static function rawDraftAnswers(int $sessionId): array
    {
        $rows = Db::table('answers')
            ->where('session_id', $sessionId)
            ->where('record_id', 0)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            return is_array($row) ? $row : $row->toArray();
        }, $rows);
    }

    private static function formatDraftAnswers(array $answers): array
    {
        $formatted = [];
        foreach ($answers as $row) {
            $json = json_decode((string) ($row['answer_json'] ?? ''), true);
            if (!is_array($json)) {
                $json = [];
            }
            if ((int) ($row['is_sensitive'] ?? 0) === 1) {
                $masked = (string) ($row['masked_text'] ?? '******');
                $json = ['masked' => $masked];
                $text = $masked;
            } else {
                $text = $row['answer_text'] ?? null;
            }

            $formatted[] = [
                'question_code' => strtoupper((string) ($row['question_code'] ?? '')),
                'answer_json' => $json,
                'answer_text' => $text,
            ];
        }

        return $formatted;
    }

    private static function prepareAnswer(array $answer, int $surveyId, int $sessionId): array
    {
        $type = (string) $answer['question_type'];
        $answerJson = $answer['answer_json'];
        $plain = $answer['answer_text'];
        $sensitive = !empty($answer['sensitive']) || CryptoService::isSensitive($type);
        $cipher = null;
        $masked = null;

        if ($sensitive) {
            $secret = (string) setting('APP_KEY', '');
            $cipher = CryptoService::encrypt(self::encode($answerJson), $secret);
            $masked = CryptoService::mask($type, (string) $plain);
            $answerJson = ['masked' => $masked];
            $plain = null;
        }

        return [
            'record_id' => 0,
            'session_id' => $sessionId,
            'survey_id' => $surveyId,
            'question_id' => (int) $answer['question_id'],
            'question_code' => (string) $answer['question_code'],
            'question_type' => $type,
            'answer_text' => $plain,
            'answer_json' => self::encode($answerJson),
            'answer_cipher' => $cipher,
            'key_version' => 1,
            'masked_text' => $masked,
            'is_sensitive' => $sensitive ? 1 : 0,
            'score' => self::optionScore($answer, $surveyId),
            'created_at' => date('Y-m-d H:i:s'),
        ];
    }

    private static function optionScore(array $answer, int $surveyId): ?float
    {
        $questionId = (int) ($answer['question_id'] ?? 0);
        if ($questionId <= 0) {
            return null;
        }

        $question = Db::table('questions')
            ->field('id')
            ->where('id', $questionId)
            ->where('survey_id', $surveyId)
            ->whereNull('deleted_at')
            ->find();
        if ($question === null) {
            return null;
        }

        $options = Db::table('options')
            ->field('id,code,score')
            ->where('question_id', $questionId)
            ->select()
            ->toArray();
        $byCode = [];
        $byId = [];
        foreach ($options as $option) {
            $byCode[strtoupper((string) $option['code'])] = $option['score'];
            $byId[(string) $option['id']] = $option['score'];
        }

        $json = $answer['answer_json'] ?? [];
        if (!is_array($json)) {
            return null;
        }

        $selected = [];
        foreach (['option_code', 'option_id'] as $key) {
            if (isset($json[$key])) {
                $selected[] = $json[$key];
            }
        }
        foreach (['option_codes', 'option_ids'] as $key) {
            if (is_array($json[$key] ?? null)) {
                $selected = array_merge($selected, $json[$key]);
            }
        }
        foreach (['items', 'rows'] as $key) {
            if (!is_array($json[$key] ?? null)) {
                continue;
            }
            foreach ($json[$key] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach (['option_code', 'option_id', 'option_codes', 'option_ids'] as $itemKey) {
                    if (isset($item[$itemKey])) {
                        if (is_array($item[$itemKey])) {
                            $selected = array_merge($selected, $item[$itemKey]);
                        } else {
                            $selected[] = $item[$itemKey];
                        }
                    }
                }
            }
        }

        $total = 0.0;
        $count = 0;
        foreach ($selected as $value) {
            $key = strtoupper(trim((string) $value));
            $score = $byCode[$key] ?? $byId[$key] ?? null;
            if ($score === null || $score === '') {
                continue;
            }
            $total += (float) $score;
            $count++;
        }

        return $count > 0 ? $total : null;
    }

    private static function resolveChannelId(int $surveyId, mixed $code): ?int
    {
        if ($code === null || $code === '') {
            return null;
        }

        $row = Db::table('channels')
            ->where('survey_id', $surveyId)
            ->where('code', (string) $code)
            ->find();

        return $row === null ? null : (int) $row['id'];
    }

    private static function resolveInvitationId(int $surveyId, mixed $token): ?int
    {
        if ($token === null || $token === '') {
            return null;
        }

        $row = Db::table('invitations')
            ->where('survey_id', $surveyId)
            ->where('token', (string) $token)
            ->find();

        return $row === null ? null : (int) $row['id'];
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
