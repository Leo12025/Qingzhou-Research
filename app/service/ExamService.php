<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

final class ExamService
{
    public const DEVICE_COOKIE = 'wj_device';

    private const DEVICE_TTL = 31536000;
    private const EVENT_TYPES = ['blur', 'copy', 'paste', 'cut', 'contextmenu', 'fullscreen_exit'];

    private const OBJECTIVE_TYPES = DraftValidator::OBJECTIVE_EXAM_TYPES;

    /**
     * 服务端签发/校验设备凭证，替代客户端自报指纹作为尝试次数口径。
     *
     * @return array{identity: string, token: string}
     */
    public static function resolveDeviceCredential(?string $token): array
    {
        $token = trim((string) $token);
        $claims = self::decodeDeviceToken($token);
        if ($claims !== null) {
            return [
                'identity' => (string) $claims['id'],
                'token' => $token,
            ];
        }

        $identity = bin2hex(random_bytes(16));

        return [
            'identity' => $identity,
            'token' => self::encodeDeviceToken($identity),
        ];
    }

    private static function encodeDeviceToken(string $identity): string
    {
        $payload = [
            'id' => $identity,
            'exp' => time() + self::DEVICE_TTL,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return $encoded . '.' . hash_hmac('sha256', $encoded, (string) setting('APP_KEY', 'change-me'));
    }

    private static function decodeDeviceToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', $parts[0], (string) setting('APP_KEY', 'change-me')), $parts[1])) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $claims = json_decode($json, true);
        if (!is_array($claims) || (int) ($claims['exp'] ?? 0) <= time()) {
            return null;
        }
        $identity = trim((string) ($claims['id'] ?? ''));

        return $identity === '' ? null : ['id' => $identity];
    }

    public static function syncPaper(int $surveyId, int $teamId, array $draft): void
    {
        self::findSurvey($surveyId, $teamId);

        $settings = is_array($draft['settings']['exam'] ?? null) ? $draft['settings']['exam'] : [];
        $totalScore = self::numeric($settings['total_score'] ?? null);
        if ($totalScore === null || $totalScore <= 0) {
            throw ApiException::validation('试卷总分必须大于 0', ['settings' => ['total_score 必须大于 0']]);
        }
        $passScore = self::numeric($settings['pass_score'] ?? 0) ?? 0.0;
        if ($passScore < 0 || $passScore > $totalScore) {
            throw ApiException::validation('及格分必须不大于总分', ['settings' => ['pass_score 不能大于 total_score']]);
        }

        $rawDuration = $settings['duration_min'] ?? null;
        $durationMin = null;
        if ($rawDuration !== null && $rawDuration !== '') {
            $durationMin = self::positiveInt($rawDuration);
            if ($durationMin === null) {
                throw ApiException::validation('考试时长必须是正整数或空', ['settings' => ['duration_min 不合法']]);
            }
        }
        $rawSample = $settings['sample_count'] ?? null;
        $sampleCount = null;
        if ($rawSample !== null && $rawSample !== '') {
            $sampleCount = self::positiveInt($rawSample);
            if ($sampleCount === null) {
                throw ApiException::validation('抽题数量必须是正整数或空', ['settings' => ['sample_count 不合法']]);
            }
        }
        $maxAttempts = self::positiveInt($settings['max_attempts'] ?? 1);
        if ($maxAttempts === null) {
            throw ApiException::validation('最大作答次数必须大于等于 1', ['settings' => ['max_attempts 不合法']]);
        }

        $release = strtolower(trim(self::stringValue($settings['result_release'] ?? 'immediate')));
        if (!in_array($release, ['immediate', 'manual', 'scheduled'], true)) {
            throw ApiException::validation('结果释放方式不合法', ['settings' => ['result_release 不合法']]);
        }
        $releaseAt = self::datetimeValue($settings['release_at'] ?? null);
        if ($release === 'scheduled' && $releaseAt === null) {
            throw ApiException::validation('定时释放必须设置释放时间', ['settings' => ['release_at 不能为空']]);
        }

        $now = self::now();
        $paperData = [
            'survey_id' => $surveyId,
            'team_id' => $teamId,
            'duration_min' => $durationMin,
            'total_score' => $totalScore,
            'pass_score' => $passScore,
            'shuffle_questions' => !empty($settings['shuffle_questions']) ? 1 : 0,
            'shuffle_options' => !empty($settings['shuffle_options']) ? 1 : 0,
            'random_count' => $sampleCount,
            'max_attempts' => $maxAttempts,
            'result_release' => $release,
            'release_at' => $releaseAt,
            'status' => 1,
            'updated_at' => $now,
        ];

        $paper = Db::table('exam_papers')
            ->where('survey_id', $surveyId)
            ->where('team_id', $teamId)
            ->find();
        if ($paper === null) {
            $paperData['created_at'] = $now;
            $paperId = (int) Db::table('exam_papers')->insertGetId($paperData);
        } else {
            $paperId = (int) $paper['id'];
            Db::table('exam_papers')->where('id', $paperId)->update($paperData);
        }

        Db::table('exam_questions')->where('paper_id', $paperId)->delete();

        $dbQuestions = self::rows(Db::table('questions')
            ->field('id')
            ->where('survey_id', $surveyId)
            ->whereNull('deleted_at')
            ->select());
        $byId = [];
        foreach ($dbQuestions as $dbQuestion) {
            $byId[(int) $dbQuestion['id']] = true;
        }
        $byCode = [];
        foreach ($draft['groups'] ?? [] as $draftGroup) {
            if (!is_array($draftGroup) || !is_array($draftGroup['questions'] ?? null)) {
                continue;
            }
            foreach ($draftGroup['questions'] as $draftQuestion) {
                if (!is_array($draftQuestion)) {
                    continue;
                }
                $code = strtoupper(trim(self::stringValue($draftQuestion['code'] ?? '')));
                $id = (int) ($draftQuestion['db_id'] ?? 0);
                if ($code !== '' && $id > 0) {
                    $byCode[$code] = $id;
                }
            }
        }

        $sortOrder = 0;
        foreach ($draft['groups'] ?? [] as $group) {
            if (!is_array($group) || !is_array($group['questions'] ?? null)) {
                continue;
            }
            foreach ($group['questions'] as $question) {
                if (!is_array($question)) {
                    continue;
                }
                $type = (string) ($question['type'] ?? '');
                if (!QuestionTypeRegistry::producesAnswer($type)) {
                    continue;
                }

                $code = strtoupper(trim(self::stringValue($question['code'] ?? '')));
                $questionId = (int) ($question['db_id'] ?? 0);
                if ($questionId <= 0 || !isset($byId[$questionId])) {
                    $questionId = $byCode[$code] ?? 0;
                }
                if ($questionId <= 0) {
                    throw ApiException::validation('题目缺少数据库 ID，请重新发布问卷', [
                        'questions' => [$code !== '' ? $code : '第 ' . ($sortOrder + 1) . ' 题'],
                    ]);
                }

                $exam = is_array($question['settings']['exam'] ?? null) ? $question['settings']['exam'] : [];
                $score = self::numeric($exam['score'] ?? 1) ?? 1.0;
                if ($score < 0) {
                    throw ApiException::validation('题目分值不能为负数', ['questions' => [$code]]);
                }
                $answer = trim(self::stringValue($exam['answer'] ?? ''));
                $manual = !empty($exam['manual_grading']);
                $objective = in_array($type, self::OBJECTIVE_TYPES, true);
                if (!$objective) {
                    $manual = true;
                }
                if ($objective && $answer === '') {
                    throw ApiException::validation('客观题必须设置标准答案', ['questions' => [$code]]);
                }
                if (!$objective && !$manual) {
                    throw ApiException::validation('主观题必须标记人工阅卷', ['questions' => [$code]]);
                }

                $analysis = self::stringOrNull($exam['analysis'] ?? null);
                $payload = [
                    'answer' => $answer,
                    'knowledge_points' => self::stringList($exam['knowledge_points'] ?? []),
                    'manual_grading' => $manual,
                    'analysis' => $analysis,
                ];
                Db::table('exam_questions')->insert([
                    'paper_id' => $paperId,
                    'question_id' => $questionId,
                    'score' => $score,
                    'answer_json' => self::encode($payload),
                    'analysis' => $analysis,
                    'sort_order' => $sortOrder,
                ]);
                $sortOrder++;
            }
        }
    }

    public static function startAttempt(array $survey, array $link, array $context): array
    {
        $surveyId = (int) ($survey['id'] ?? 0);
        $teamId = (int) ($survey['team_id'] ?? 0);
        $paper = self::findPaper($surveyId, $teamId);
        $settings = self::paperSettings($paper);

        $sessionId = (int) ($context['session_id'] ?? 0);
        if ($sessionId <= 0) {
            throw ApiException::validation('考试会话尚未创建');
        }
        $sessionRow = self::toArray(Db::table('answer_sessions')
            ->where('id', $sessionId)
            ->where('survey_id', $surveyId)
            ->find());
        if ($sessionRow === null) {
            throw ApiException::validation('考试会话不存在');
        }

        $fingerprint = trim(self::stringValue($context['device_fingerprint'] ?? ($sessionRow['device_fingerprint'] ?? '')));
        $userId = (int) ($context['user_id'] ?? ($sessionRow['respondent_id'] ?? 0));
        $trustedIdentity = trim(self::stringValue($context['trusted_identity'] ?? ($sessionRow['trusted_identity'] ?? '')));
        $existing = self::countAttempts($paper, $surveyId, $teamId, $userId, $fingerprint, $trustedIdentity);
        $maxAttempts = max(1, (int) $paper['max_attempts']);
        if ($existing >= $maxAttempts) {
            throw ApiException::validation('已达到最大作答次数');
        }

        $versionId = (int) ($link['version_id'] ?? ($sessionRow['version_id'] ?? 0));
        $snapshot = SurveyService::snapshotForSurvey($surveyId, $versionId);
        [$questionOrder, $optionOrder] = self::buildOrders($snapshot, $settings);

        $now = self::now();
        $durationMin = $settings['duration_min'];
        $deadlineAt = $durationMin !== null && $durationMin > 0
            ? date('Y-m-d H:i:s', time() + $durationMin * 60)
            : null;
        $releaseAt = $settings['result_release'] === 'scheduled' ? $settings['release_at'] : null;

        $attemptId = (int) Db::table('exam_attempts')->insertGetId([
            'paper_id' => (int) $paper['id'],
            'session_id' => $sessionId,
            'user_id' => $userId > 0 ? $userId : null,
            'trusted_identity' => $trustedIdentity !== '' ? $trustedIdentity : null,
            'attempt_no' => $existing + 1,
            'started_at' => $now,
            'submitted_at' => null,
            'score' => null,
            'status' => 'in_progress',
            'deadline_at' => $deadlineAt,
            'question_order_json' => self::encode($questionOrder),
            'option_order_json' => self::encode($optionOrder),
            'release_at' => $releaseAt,
            'cheat_count' => 0,
        ]);

        return [
            'attempt_id' => $attemptId,
            'deadline_at' => $deadlineAt,
            'duration_min' => $durationMin,
            'pass_score' => (float) $paper['pass_score'],
            'total_score' => (float) $paper['total_score'],
            'attempt_no' => $existing + 1,
            'cheat_count' => 0,
        ];
    }

    public static function applyQuestions(string $token, array $session, array $snapshot): array
    {
        $attempt = self::findAttemptBySession($token, $session);
        if ($attempt === null) {
            return [];
        }

        $surveyId = (int) ($session['survey_id'] ?? ($attempt['survey_id'] ?? 0));
        $teamId = (int) ($session['team_id'] ?? 0);
        $paper = self::findPaper($surveyId, $teamId);
        $settings = self::paperSettings($paper);

        $order = self::decode($attempt['question_order_json'] ?? null);
        $optionOrder = self::decode($attempt['option_order_json'] ?? null);

        return [
            'groups' => self::filterSnapshotGroups($snapshot, $order, $optionOrder),
            'settings' => ['exam' => $settings],
            'exam' => [
                'attempt_id' => (int) $attempt['id'],
                'duration_min' => $settings['duration_min'],
                'deadline_at' => $attempt['deadline_at'] ?? null,
                'pass_score' => $settings['pass_score'],
                'total_score' => $settings['total_score'],
                'attempt_no' => (int) $attempt['attempt_no'],
                'cheat_count' => (int) $attempt['cheat_count'],
                'result_release' => $settings['result_release'],
                'release_at' => $attempt['release_at'] ?? null,
                'status' => (string) $attempt['status'],
            ],
        ];
    }

    public static function grade(string $token, array $session, array $snapshot, array $validated, int $recordId): void
    {
        $attempt = self::findAttemptBySession($token, $session);
        if ($attempt === null) {
            return;
        }
        $surveyId = (int) ($session['survey_id'] ?? ($attempt['survey_id'] ?? 0));
        $teamId = (int) ($session['team_id'] ?? 0);
        $paper = self::findPaper($surveyId, $teamId);
        $configs = self::loadQuestionConfigs((int) $paper['id']);
        $questionMap = AnswerValidator::questionMap($snapshot);

        $answers = [];
        foreach (self::answersForRecord($recordId, $surveyId) as $row) {
            $answers[strtoupper((string) $row['question_code'])] = $row;
        }
        foreach ($validated as $answer) {
            if (!is_array($answer)) {
                continue;
            }
            $code = strtoupper(trim(self::stringValue($answer['question_code'] ?? '')));
            if ($code !== '') {
                $answers[$code] = $answer;
            }
        }

        $attemptId = (int) $attempt['id'];
        $reviewCount = 0;
        $objectiveScore = 0.0;
        foreach ($answers as $code => $answer) {
            $question = $questionMap[$code] ?? [];
            $questionId = (int) ($answer['question_id'] ?? ($question['db_id'] ?? 0));
            $config = $configs[$questionId] ?? null;
            if ($config === null) {
                continue;
            }
            $type = (string) ($answer['question_type'] ?? ($question['type'] ?? ''));
            $objective = in_array($type, self::OBJECTIVE_TYPES, true) && !$config['manual_grading'];

            if (!$objective) {
                self::createReviewItem($attemptId, $questionId, $code, (float) $config['score'], $recordId);
                $reviewCount++;
                continue;
            }

            $correct = self::isAnswerCorrect($type, (string) $config['answer'], $answer);
            $score = $correct ? (float) $config['score'] : 0.0;
            $objectiveScore += $score;
            Db::table('answers')
                ->where('record_id', $recordId)
                ->where('question_id', $questionId)
                ->update([
                    'score' => $score,
                    'is_correct' => $correct ? 1 : 0,
                    'review_status' => 'objective',
                ]);
        }

        if ($reviewCount === 0) {
            self::finalizeAttempt($attemptId);
            return;
        }

        Db::table('exam_attempts')->where('id', $attemptId)->update([
            'objective_score' => $objectiveScore,
            'review_score' => null,
            'score' => null,
            'status' => 'submitted',
            'submitted_at' => self::now(),
        ]);
    }

    public static function finalizeAttempt(int $attemptId): array
    {
        $attempt = self::findAttemptInternal($attemptId);
        $paper = self::findPaper((int) $attempt['survey_id'], (int) $attempt['team_id']);
        $objective = self::sumObjectiveScore($attempt);
        $review = self::sumReviewScore($attemptId);
        $now = self::now();

        $pending = (int) Db::table('exam_review_items')
            ->where('attempt_id', $attemptId)
            ->where('status', 'pending')
            ->count();
        if ($pending > 0) {
            Db::table('exam_attempts')->where('id', $attemptId)->update([
                'objective_score' => $objective,
                'status' => 'submitted',
                'submitted_at' => $attempt['submitted_at'] ?? $now,
            ]);
            $attempt = self::findAttemptInternal($attemptId);
            return self::buildReport($attempt, $paper, true);
        }

        $score = $objective + $review;
        $passScore = (float) $paper['pass_score'];
        $releasedAt = $attempt['released_at'] ?? null;
        if ($releasedAt === null) {
            $releasedAt = self::resolveReleasedAt($paper, $attempt);
        }
        Db::table('exam_attempts')->where('id', $attemptId)->update([
            'objective_score' => $objective,
            'review_score' => $review,
            'score' => $score,
            'is_pass' => $score >= $passScore ? 1 : 0,
            'status' => 'graded',
            'submitted_at' => $attempt['submitted_at'] ?? $now,
            'released_at' => $releasedAt,
        ]);

        $attempt = self::findAttemptInternal($attemptId);
        return self::buildReport($attempt, $paper, true);
    }

    /**
     * 限时考试到点后的服务端兜底交卷：用已自动保存的答案完成判分与汇总。
     */
    public static function finalizeExpiredAttempt(string $token, array $session): ?array
    {
        if ((string) ($session['survey_type'] ?? '') !== 'exam') {
            return null;
        }
        $attempt = self::findAttemptBySession($token, $session);
        if ($attempt === null || (string) ($attempt['status'] ?? '') !== 'in_progress') {
            return null;
        }

        $deadline = (string) ($attempt['deadline_at'] ?? ($session['expires_at'] ?? ''));
        if ($deadline === '' || strtotime($deadline) > time()) {
            return null;
        }

        $sessionId = (int) ($session['id'] ?? 0);
        $surveyId = (int) ($session['survey_id'] ?? 0);
        $teamId = (int) ($session['team_id'] ?? 0);
        $attemptId = (int) $attempt['id'];
        $now = self::now();

        $existingRecord = Db::table('answer_records')->where('session_id', $sessionId)->find();
        if ($existingRecord !== null) {
            Db::table('answer_sessions')->where('id', $sessionId)->update([
                'status' => 'submitted',
                'updated_at' => $now,
            ]);

            return self::finalizeAttempt($attemptId);
        }

        $savedRows = self::rows(Db::table('answers')
            ->where('session_id', $sessionId)
            ->where('record_id', 0)
            ->select());

        Db::startTrans();
        try {
            $recordId = (int) Db::table('answer_records')->insertGetId([
                'survey_id' => $surveyId,
                'version_id' => (int) ($session['version_id'] ?? 0),
                'session_id' => $sessionId,
                'channel_id' => $session['channel_id'] ?? null,
                'invitation_id' => $session['invitation_id'] ?? null,
                'respondent_id' => $session['respondent_id'] ?? null,
                'ip' => $session['ip'] ?? null,
                'region_json' => '[]',
                'duration_sec' => max(0, strtotime($now) - strtotime((string) ($session['started_at'] ?? $now))),
                'status' => 'valid',
                'invalid_reason' => null,
                'idempotency_key' => 'auto:' . $sessionId,
                'submitted_at' => $now,
            ]);
            foreach ($savedRows as $row) {
                Db::table('answers')->where('id', (int) $row['id'])->update(['record_id' => $recordId]);
            }
            Db::table('exam_attempts')->where('id', $attemptId)->update([
                'status' => 'submitted',
                'submitted_at' => $now,
            ]);
            Db::table('answer_sessions')->where('id', $sessionId)->update([
                'status' => 'submitted',
                'updated_at' => $now,
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        $snapshot = SurveyService::snapshotForSurvey($surveyId, (int) ($session['version_id'] ?? 0));
        $validated = [];
        foreach ($savedRows as $row) {
            $validated[] = [
                'question_code' => strtoupper((string) ($row['question_code'] ?? '')),
                'question_id' => (int) ($row['question_id'] ?? 0),
                'question_type' => (string) ($row['question_type'] ?? ''),
                'answer_text' => $row['answer_text'] ?? null,
                'answer_json' => self::decode($row['answer_json'] ?? null),
                'is_sensitive' => (int) ($row['is_sensitive'] ?? 0),
            ];
        }

        self::grade($token, $session, $snapshot, $validated, $recordId);
        try {
            SurveyStatsService::incrementAggregates($surveyId, $recordId, $validated);
        } catch (Throwable $exception) {
            // 聚合失败不影响自动交卷结果。
        }

        return self::finalizeAttempt($attemptId);
    }

    public static function result(string $token, array $session, array $record, array $base): array
    {
        $surveyId = (int) ($record['survey_id'] ?? ($session['survey_id'] ?? 0));
        $teamId = (int) ($session['team_id'] ?? 0);
        $survey = self::toArray(Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find());
        if ($survey === null || (string) $survey['type'] !== 'exam') {
            return $base;
        }

        $attempt = self::findAttemptBySession($token, $session);
        if ($attempt === null) {
            return $base;
        }
        $paper = self::findPaper($surveyId, $teamId);
        if ((string) $paper['result_release'] === 'scheduled'
            && $attempt['score'] !== null
            && empty($attempt['released_at'])) {
            $releaseAt = $attempt['release_at'] ?? ($paper['release_at'] ?? null);
            if ($releaseAt !== null && strtotime((string) $releaseAt) <= time()) {
                $releasedAt = self::now();
                Db::table('exam_attempts')->where('id', (int) $attempt['id'])->update([
                    'released_at' => $releasedAt,
                ]);
                $attempt['released_at'] = $releasedAt;
            }
        }
        $report = self::buildReport($attempt, $paper, false);

        if ($report['release_status'] !== 'released') {
            $base['score'] = null;
            $base['exam'] = [
                'release_status' => $report['release_status'],
                'pass_score' => $report['pass_score'],
                'total_score' => $report['total_score'],
                'attempts' => $report['attempts'],
                'released_at' => null,
            ];
            return $base;
        }

        $base['score'] = $report['score'];
        $base['exam'] = [
            'release_status' => $report['release_status'],
            'score' => $report['score'],
            'pass_score' => $report['pass_score'],
            'total_score' => $report['total_score'],
            'passed' => $report['passed'],
            'knowledge_accuracy' => $report['knowledge_accuracy'],
            'details' => $report['details'],
            'attempts' => $report['attempts'],
            'released_at' => $report['released_at'],
        ];

        return $base;
    }

    public static function reviewItems(int $surveyId, int $teamId): array
    {
        self::findSurvey($surveyId, $teamId);

        $rows = self::rows(Db::table('exam_review_items')
            ->field([
                'exam_review_items.id',
                'exam_review_items.attempt_id',
                'exam_review_items.question_id',
                'exam_review_items.question_code',
                'exam_review_items.max_score',
                'exam_review_items.review_score',
                'exam_review_items.comment',
                'exam_review_items.status',
                'exam_attempts.submitted_at',
                'questions.title',
                'answers.answer_text',
                'answers.answer_json',
            ])
            ->join('exam_attempts', 'exam_attempts.id = exam_review_items.attempt_id')
            ->join('answer_sessions', 'answer_sessions.id = exam_attempts.session_id')
            ->join('surveys', 'surveys.id = answer_sessions.survey_id')
            ->leftJoin('answer_records', 'answer_records.session_id = answer_sessions.id')
            ->leftJoin('answers', 'answers.record_id = answer_records.id AND answers.question_id = exam_review_items.question_id')
            ->leftJoin('questions', 'questions.id = exam_review_items.question_id')
            ->where('surveys.id', $surveyId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->where('exam_review_items.status', 'pending')
            ->order('exam_attempts.submitted_at', 'asc')
            ->order('exam_review_items.id', 'asc')
            ->select());

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'attempt_id' => (int) $row['attempt_id'],
                'question_id' => (int) $row['question_id'],
                'question_code' => (string) ($row['question_code'] ?? ''),
                'title' => trim(strip_tags((string) ($row['title'] ?? ''))),
                'answer' => self::formatReviewAnswer($row['answer_text'] ?? null, $row['answer_json'] ?? null),
                'max_score' => (float) $row['max_score'],
                'review_score' => $row['review_score'] !== null ? (float) $row['review_score'] : null,
                'comment' => (string) ($row['comment'] ?? ''),
                'status' => (string) $row['status'],
                'submitted_at' => $row['submitted_at'] ?? null,
            ];
        }

        return ['items' => $items];
    }

    public static function gradeReview(int $attemptId, int $userId, int $teamId, array $items): array
    {
        $attempt = self::findAttemptForAdmin($attemptId, $userId, $teamId, true);
        if ($items === []) {
            throw ApiException::validation('评分项不能为空', ['items' => ['请至少提交一项评分']]);
        }
        if ((string) ($attempt['status'] ?? '') !== 'submitted') {
            throw ApiException::validation('当前场次不可阅卷');
        }

        $now = self::now();
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw ApiException::validation('评分项格式错误', ['items' => ['评分项格式错误']]);
            }
            $itemId = (int) ($item['id'] ?? 0);
            if ($itemId <= 0) {
                throw ApiException::validation('评分项缺少 ID', ['items' => ['评分项缺少 ID']]);
            }
            $row = self::toArray(Db::table('exam_review_items')
                ->where('id', $itemId)
                ->where('attempt_id', $attemptId)
                ->find());
            if ($row === null) {
                throw ApiException::authForbidden();
            }
            if ((string) ($row['status'] ?? 'pending') !== 'pending') {
                throw ApiException::validation('评分项已处理', [
                    'items' => ['题目 ' . (string) ($row['question_code'] ?? $row['question_id']) . ' 已评分'],
                ]);
            }
            $score = self::numeric($item['score'] ?? null);
            $maxScore = (float) $row['max_score'];
            if ($score === null || $score < 0 || $score > $maxScore) {
                throw ApiException::validation('评分必须在 0 到题目满分之间', [
                    'items' => ['题目 ' . (string) ($row['question_code'] ?? $row['question_id']) . ' 评分不合法'],
                ]);
            }
            $comment = trim(strip_tags(self::stringValue($item['comment'] ?? '')));

            $comment = $comment === ''
                ? null
                : (function_exists('mb_substr') ? mb_substr($comment, 0, 2000) : substr($comment, 0, 2000));
            Db::table('exam_review_items')->where('id', $itemId)->update([
                'review_score' => $score,
                'reviewer_id' => $userId,
                'comment' => $comment,
                'reviewed_at' => $now,
                'status' => 'graded',
            ]);
            Db::table('answers')
                ->where('session_id', (int) $attempt['session_id'])
                ->where('question_id', (int) $row['question_id'])
                ->update([
                    'score' => $score,
                    'is_correct' => null,
                    'review_status' => 'reviewed',
                ]);
        }

        self::finalizeAttempt($attemptId);
        return self::report($attemptId, $userId, $teamId);
    }

    public static function attemptSurveyId(int $attemptId, int $teamId): int
    {
        return (int) self::findAttemptForAdmin($attemptId, 0, $teamId, false)['survey_id'];
    }

    public static function report(int $attemptId, int $userId, int $teamId): array
    {
        $attempt = self::findAttemptForAdmin($attemptId, $userId, $teamId, false);
        $paper = self::findPaper((int) $attempt['survey_id'], $teamId);

        return self::buildReport($attempt, $paper, true);
    }

    public static function attempts(int $surveyId, int $teamId, array $params): array
    {
        self::findSurvey($surveyId, $teamId);
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($params['per_page'] ?? 20)));

        $query = Db::table('exam_attempts')
            ->field([
                'exam_attempts.id AS attempt_id',
                'exam_attempts.session_id',
                'exam_attempts.user_id',
                'exam_attempts.attempt_no',
                'exam_attempts.started_at',
                'exam_attempts.submitted_at',
                'exam_attempts.score',
                'exam_attempts.objective_score',
                'exam_attempts.review_score',
                'exam_attempts.is_pass',
                'exam_attempts.status',
                'exam_attempts.released_at',
                'exam_attempts.cheat_count',
            ])
            ->join('answer_sessions', 'answer_sessions.id = exam_attempts.session_id')
            ->join('surveys', 'surveys.id = answer_sessions.survey_id')
            ->where('surveys.id', $surveyId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at');
        if (isset($params['status']) && $params['status'] !== '') {
            $query->where('exam_attempts.status', (string) $params['status']);
        }

        $total = (clone $query)->count();
        $rows = $query->order('exam_attempts.id', 'desc')
            ->page($page, $perPage)
            ->select()
            ->toArray();

        $items = array_map(static function (array $row): array {
            $row['attempt_id'] = (int) $row['attempt_id'];
            $row['session_id'] = (int) $row['session_id'];
            $row['user_id'] = $row['user_id'] !== null ? (int) $row['user_id'] : null;
            $row['attempt_no'] = (int) $row['attempt_no'];
            $row['score'] = $row['score'] !== null ? (float) $row['score'] : null;
            $row['objective_score'] = $row['objective_score'] !== null ? (float) $row['objective_score'] : null;
            $row['review_score'] = $row['review_score'] !== null ? (float) $row['review_score'] : null;
            $row['is_pass'] = $row['is_pass'] !== null ? (bool) (int) $row['is_pass'] : null;
            $row['cheat_count'] = (int) $row['cheat_count'];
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

    public static function recordEvent(string $token, string $type, string $eventId = ''): array
    {
        $type = strtolower(trim($type));
        if (!in_array($type, self::EVENT_TYPES, true)) {
            throw ApiException::validation('不支持的事件类型', ['type' => ['仅支持 blur/copy/paste/cut/contextmenu/fullscreen_exit']]);
        }

        $session = self::toArray(Db::table('answer_sessions')
            ->field('answer_sessions.*, surveys.team_id AS team_id')
            ->join('surveys', 'surveys.id = answer_sessions.survey_id')
            ->where('answer_sessions.token', $token)
            ->whereNull('surveys.deleted_at')
            ->find());
        if ($session === null) {
            throw ApiException::shareHashNotFound();
        }
        $attemptRow = self::toArray(Db::table('exam_attempts')
            ->field('id,status,cheat_count')
            ->where('session_id', (int) $session['id'])
            ->order('id', 'desc')
            ->find());
        if (
            $attemptRow === null
            || (string) ($session['status'] ?? '') === 'submitted'
            || (string) ($attemptRow['status'] ?? '') !== 'in_progress'
        ) {
            return ['count' => (int) ($attemptRow['cheat_count'] ?? 0)];
        }
        $attemptId = (int) $attemptRow['id'];
        $count = (int) ($attemptRow['cheat_count'] ?? 0);

        $eventId = trim($eventId);
        if ($eventId !== '') {
            $duplicate = Db::table('exam_events')
                ->where('session_id', (int) $session['id'])
                ->where('event_id', $eventId)
                ->find();
            if ($duplicate !== null) {
                return ['count' => $count];
            }
        }

        try {
            Db::table('exam_events')->insert([
                'team_id' => (int) $session['team_id'],
                'survey_id' => (int) $session['survey_id'],
                'session_id' => (int) $session['id'],
                'attempt_id' => $attemptId,
                'event_id' => $eventId !== '' ? $eventId : null,
                'event_type' => $type,
                'payload_json' => null,
                'created_at' => self::now(),
            ]);
        } catch (Throwable $exception) {
            if (stripos($exception->getMessage(), 'duplicate') !== false) {
                return ['count' => $count];
            }
            throw $exception;
        }

        Db::table('exam_attempts')->where('id', $attemptId)->update([
            'cheat_count' => Db::raw('cheat_count + 1'),
        ]);

        return ['count' => (int) Db::table('exam_attempts')->where('id', $attemptId)->value('cheat_count')];
    }

    private static function findSurvey(int $surveyId, int $teamId): array
    {
        $row = self::toArray(Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find());
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return $row;
    }

    private static function findPaper(int $surveyId, int $teamId): array
    {
        $row = self::toArray(Db::table('exam_papers')
            ->where('survey_id', $surveyId)
            ->where('team_id', $teamId)
            ->find());
        if ($row === null) {
            throw ApiException::validation('试卷不存在或尚未发布');
        }

        return $row;
    }

    private static function findAttemptBySession(string $token, array $session): ?array
    {
        $sessionId = (int) ($session['id'] ?? 0);
        $teamId = (int) ($session['team_id'] ?? 0);
        if ($sessionId <= 0 || $teamId <= 0) {
            return null;
        }

        return self::toArray(Db::table('exam_attempts')
            ->field([
                'exam_attempts.*',
                'answer_sessions.survey_id AS survey_id',
                'answer_sessions.version_id AS version_id',
                'answer_sessions.device_fingerprint AS device_fingerprint',
            ])
            ->join('answer_sessions', 'answer_sessions.id = exam_attempts.session_id')
            ->join('surveys', 'surveys.id = answer_sessions.survey_id')
            ->where('exam_attempts.session_id', $sessionId)
            ->where('answer_sessions.token', $token)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->order('exam_attempts.id', 'desc')
            ->find());
    }

    private static function findAttemptInternal(int $attemptId): array
    {
        $row = self::toArray(Db::table('exam_attempts')
            ->field([
                'exam_attempts.*',
                'answer_sessions.survey_id AS survey_id',
                'answer_sessions.version_id AS version_id',
                'answer_sessions.device_fingerprint AS device_fingerprint',
                'surveys.team_id AS team_id',
            ])
            ->join('answer_sessions', 'answer_sessions.id = exam_attempts.session_id')
            ->join('surveys', 'surveys.id = answer_sessions.survey_id')
            ->where('exam_attempts.id', $attemptId)
            ->whereNull('surveys.deleted_at')
            ->find());
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return $row;
    }

    private static function findAttemptForAdmin(int $attemptId, int $userId, int $teamId, bool $requireEdit): array
    {
        $attempt = self::findAttemptInternal($attemptId);
        if ((int) $attempt['team_id'] !== $teamId) {
            throw ApiException::authForbidden();
        }
        if ($userId > 0) {
            $surveyId = (int) $attempt['survey_id'];
            $allowed = $requireEdit
                ? AccessService::canEditSurvey($userId, $surveyId)
                : AccessService::canReviewExam($userId, $surveyId);
            if (!$allowed) {
                throw ApiException::authForbidden();
            }
        }

        return $attempt;
    }

    private static function countAttempts(
        array $paper,
        int $surveyId,
        int $teamId,
        int $userId,
        string $fingerprint,
        string $trustedIdentity = ''
    ): int {
        $base = Db::table('exam_attempts')
            ->join('answer_sessions', 'answer_sessions.id = exam_attempts.session_id')
            ->join('surveys', 'surveys.id = answer_sessions.survey_id')
            ->where('exam_attempts.paper_id', (int) $paper['id'])
            ->where('surveys.id', $surveyId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at');

        if ($trustedIdentity !== '') {
            return (int) (clone $base)->where('exam_attempts.trusted_identity', $trustedIdentity)->count();
        }

        $byUser = 0;
        if ($userId > 0) {
            $byUser = (int) (clone $base)->where('exam_attempts.user_id', $userId)->count();
        }
        $byDevice = 0;
        if ($fingerprint !== '') {
            $byDevice = (int) (clone $base)->where('answer_sessions.device_fingerprint', $fingerprint)->count();
        }

        return max($byUser, $byDevice);
    }

    private static function paperSettings(array $paper): array
    {
        return [
            'duration_min' => $paper['duration_min'] !== null ? (int) $paper['duration_min'] : null,
            'pass_score' => (float) $paper['pass_score'],
            'total_score' => (float) $paper['total_score'],
            'sample_count' => $paper['random_count'] !== null ? (int) $paper['random_count'] : null,
            'shuffle_questions' => (int) $paper['shuffle_questions'] === 1,
            'shuffle_options' => (int) $paper['shuffle_options'] === 1,
            'max_attempts' => (int) $paper['max_attempts'],
            'result_release' => (string) $paper['result_release'],
            'release_at' => $paper['release_at'] ?? null,
        ];
    }

    private static function buildOrders(array $snapshot, array $settings): array
    {
        $codes = [];
        $optionMap = [];
        foreach ($snapshot['groups'] ?? [] as $group) {
            if (!is_array($group) || !is_array($group['questions'] ?? null)) {
                continue;
            }
            foreach ($group['questions'] as $question) {
                if (!is_array($question)) {
                    continue;
                }
                $code = strtoupper(trim(self::stringValue($question['code'] ?? '')));
                if ($code === '' || !QuestionTypeRegistry::producesAnswer((string) ($question['type'] ?? ''))) {
                    continue;
                }
                $codes[] = $code;
                $optionCodes = [];
                foreach ($question['options'] ?? [] as $option) {
                    if (!is_array($option)) {
                        continue;
                    }
                    $optionCode = strtoupper(trim(self::stringValue($option['code'] ?? '')));
                    if ($optionCode !== '') {
                        $optionCodes[] = $optionCode;
                    }
                }
                $optionMap[$code] = array_values(array_unique($optionCodes));
            }
        }

        $sample = (int) ($settings['sample_count'] ?? 0);
        if ($sample > 0 && count($codes) > $sample) {
            shuffle($codes);
            $codes = array_slice($codes, 0, $sample);
        }
        if (!empty($settings['shuffle_questions'])) {
            shuffle($codes);
        }
        $codes = array_values(array_unique($codes));

        $optionOrder = [];
        foreach ($codes as $code) {
            $optionCodes = $optionMap[$code] ?? [];
            if (!empty($settings['shuffle_options'])) {
                shuffle($optionCodes);
            }
            $optionOrder[$code] = array_values($optionCodes);
        }

        return [$codes, $optionOrder];
    }

    private static function filterSnapshotGroups(array $snapshot, array $order, array $optionOrder): array
    {
        $source = self::stripGroupsExamSettings(is_array($snapshot['groups'] ?? null) ? $snapshot['groups'] : []);
        if ($order === []) {
            return $source;
        }

        $positions = array_flip($order);
        $questionMap = [];
        $groupByCode = [];
        foreach ($source as $index => $group) {
            if (!is_array($group) || !is_array($group['questions'] ?? null)) {
                continue;
            }
            foreach ($group['questions'] as $question) {
                if (!is_array($question)) {
                    continue;
                }
                $code = strtoupper(trim(self::stringValue($question['code'] ?? '')));
                if ($code === '' || !isset($positions[$code])) {
                    continue;
                }
                $questionMap[$code] = $question;
                $groupByCode[$code] = $index;
            }
        }

        $groupIndexes = [];
        foreach ($order as $code) {
            if (isset($groupByCode[$code])) {
                $groupIndexes[$groupByCode[$code]] = $groupByCode[$code];
            }
        }

        $groups = [];
        foreach ($groupIndexes as $index) {
            $group = $source[$index] ?? null;
            if (!is_array($group)) {
                continue;
            }
            $questions = [];
            foreach ($order as $code) {
                if (($groupByCode[$code] ?? null) !== $index || !isset($questionMap[$code])) {
                    continue;
                }
                $question = $questionMap[$code];
                $allowedOptions = $optionOrder[$code] ?? [];
                if (is_array($allowedOptions) && $allowedOptions !== [] && is_array($question['options'] ?? null)) {
                    $positionsByCode = [];
                    foreach ($allowedOptions as $position => $optionCode) {
                        $positionsByCode[strtoupper((string) $optionCode)] = $position;
                    }
                    $options = [];
                    foreach ($question['options'] as $option) {
                        if (!is_array($option)) {
                            continue;
                        }
                        $optionCode = strtoupper(trim(self::stringValue($option['code'] ?? '')));
                        if (!isset($positionsByCode[$optionCode])) {
                            continue;
                        }
                        $option['sort_order'] = $positionsByCode[$optionCode];
                        $options[$positionsByCode[$optionCode]] = $option;
                    }
                    ksort($options);
                    $question['options'] = array_values($options);
                }
                $question['sort_order'] = count($questions);
                $questions[] = $question;
            }
            if ($questions === []) {
                continue;
            }
            $group['questions'] = $questions;
            $group['sort_order'] = count($groups);
            $groups[] = $group;
        }

        return $groups;
    }

    private static function stripGroupsExamSettings(array $groups): array
    {
        $cleaned = [];
        foreach ($groups as $key => $group) {
            if (!is_array($group)) {
                $cleaned[$key] = $group;
                continue;
            }
            if (is_array($group['questions'] ?? null)) {
                foreach ($group['questions'] as $questionKey => $question) {
                    if (is_array($question) && isset($question['settings']['exam'])) {
                        unset($question['settings']['exam']);
                    }
                    $group['questions'][$questionKey] = $question;
                }
            }
            $cleaned[$key] = $group;
        }

        return $cleaned;
    }

    private static function loadQuestionConfigs(int $paperId): array
    {
        $rows = self::rows(Db::table('exam_questions')->where('paper_id', $paperId)->select());
        $configs = [];
        foreach ($rows as $row) {
            $payload = self::decode($row['answer_json'] ?? null);
            $configs[(int) $row['question_id']] = [
                'score' => (float) $row['score'],
                'answer' => self::stringValue($payload['answer'] ?? ''),
                'knowledge_points' => self::stringList($payload['knowledge_points'] ?? []),
                'manual_grading' => !empty($payload['manual_grading']),
                'analysis' => $row['analysis'] !== null ? (string) $row['analysis'] : null,
            ];
        }

        return $configs;
    }

    private static function answersForRecord(int $recordId, int $surveyId): array
    {
        if ($recordId <= 0) {
            return [];
        }
        $rows = self::rows(Db::table('answers')
            ->where('record_id', $recordId)
            ->where('survey_id', $surveyId)
            ->select());
        $answers = [];
        foreach ($rows as $row) {
            $answers[] = [
                'question_code' => strtoupper((string) $row['question_code']),
                'question_id' => (int) $row['question_id'],
                'question_type' => (string) $row['question_type'],
                'answer_json' => self::decode($row['answer_json'] ?? null),
                'answer_text' => $row['answer_text'] ?? null,
                'score' => $row['score'] ?? null,
                'is_correct' => $row['is_correct'] ?? null,
            ];
        }

        return $answers;
    }

    private static function createReviewItem(
        int $attemptId,
        int $questionId,
        string $code,
        float $maxScore,
        int $recordId
    ): void {
        $data = [
            'question_code' => mb_substr($code, 0, 32),
            'max_score' => $maxScore,
            'status' => 'pending',
            'review_score' => null,
        ];
        $existing = Db::table('exam_review_items')
            ->where('attempt_id', $attemptId)
            ->where('question_id', $questionId)
            ->find();
        if ($existing === null) {
            $data['attempt_id'] = $attemptId;
            $data['question_id'] = $questionId;
            Db::table('exam_review_items')->insert($data);
        } else {
            Db::table('exam_review_items')->where('id', (int) $existing['id'])->update($data);
        }

        Db::table('answers')
            ->where('record_id', $recordId)
            ->where('question_id', $questionId)
            ->update([
                'score' => null,
                'is_correct' => null,
                'review_status' => 'reviewing',
            ]);
    }

    private static function isAnswerCorrect(string $type, string $expected, array $answer): bool
    {
        $values = self::submittedValues($answer);
        if ($values === []) {
            return false;
        }

        if ($type === 'true_false') {
            $expectedBool = self::boolValue($expected);
            return $expectedBool !== null && self::boolValue($values[0]) === $expectedBool;
        }
        if ($type === 'multiple_choice') {
            $expectedSet = self::codeSet($expected);
            $actualSet = [];
            foreach ($values as $value) {
                foreach (self::codeSet($value) as $code) {
                    $actualSet[$code] = true;
                }
            }
            return $expectedSet !== []
                && count($expectedSet) === count($actualSet)
                && array_diff_key($expectedSet, $actualSet) === [];
        }

        $actual = $values[0];
        if ($type === 'blank_fill') {
            $normalizedActual = self::lower(trim(strip_tags($actual)));
            foreach (preg_split('/[|｜]/u', $expected) ?: [] as $candidate) {
                $normalizedCandidate = self::lower(trim(strip_tags($candidate)));
                if ($normalizedCandidate !== '' && $normalizedCandidate === $normalizedActual) {
                    return true;
                }
            }
            return false;
        }
        if ($type === 'calculation') {
            if (is_numeric($expected) && is_numeric($actual)) {
                return abs((float) $expected - (float) $actual) < 0.005;
            }
            return trim($expected) === trim($actual);
        }

        return self::lower(trim($expected)) === self::lower(trim($actual));
    }

    private static function submittedValues(array $answer): array
    {
        $json = $answer['answer_json'] ?? [];
        if (!is_array($json)) {
            $json = [];
        }
        $values = [];
        foreach (['option_code', 'option_id', 'value', 'text', 'plain'] as $key) {
            if (isset($json[$key]) && is_scalar($json[$key])) {
                $values[] = (string) $json[$key];
            }
        }
        foreach (['option_codes', 'option_ids'] as $key) {
            foreach (self::stringList($json[$key] ?? []) as $value) {
                $values[] = $value;
            }
        }
        foreach (['items', 'rows'] as $key) {
            foreach ($json[$key] ?? [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach (['option_code', 'option_id', 'value'] as $itemKey) {
                    if (isset($item[$itemKey]) && is_scalar($item[$itemKey])) {
                        $values[] = (string) $item[$itemKey];
                    }
                }
            }
        }
        if (isset($answer['answer_text']) && is_scalar($answer['answer_text'])) {
            $values[] = (string) $answer['answer_text'];
        }

        return array_values(array_filter(array_unique($values), static fn(string $value): bool => $value !== ''));
    }

    private static function codeSet(string $value): array
    {
        $parts = preg_split('/[,，、|\/\s]+/u', $value) ?: [];
        $set = [];
        foreach ($parts as $part) {
            $part = strtoupper(trim($part));
            if ($part !== '') {
                $set[$part] = true;
            }
        }

        return $set;
    }

    private static function boolValue(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value !== 0.0;
        }
        if (!is_string($value)) {
            return null;
        }
        $normalized = self::lower(trim($value));
        if (in_array($normalized, ['1', 'true', 'yes', 'y', 't', '对', '正确', '是'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'n', 'f', '错', '错误', '否'], true)) {
            return false;
        }

        return null;
    }

    private static function sumObjectiveScore(array $attempt): float
    {
        $row = self::toArray(Db::table('answers')
            ->where('session_id', (int) $attempt['session_id'])
            ->where('review_status', 'objective')
            ->field('COALESCE(SUM(score), 0) AS total')
            ->find());
        if ($row !== null && isset($row['total'])) {
            return (float) $row['total'];
        }

        return (float) ($attempt['objective_score'] ?? 0);
    }

    private static function sumReviewScore(int $attemptId): float
    {
        $row = self::toArray(Db::table('exam_review_items')
            ->where('attempt_id', $attemptId)
            ->whereNotNull('review_score')
            ->field('COALESCE(SUM(review_score), 0) AS total')
            ->find());

        return $row === null || !isset($row['total']) ? 0.0 : (float) $row['total'];
    }

    private static function resolveReleasedAt(array $paper, array $attempt): ?string
    {
        if ((string) $paper['result_release'] === 'scheduled') {
            $releaseAt = $attempt['release_at'] ?? ($paper['release_at'] ?? null);
            if ($releaseAt === null || strtotime((string) $releaseAt) === false
                || strtotime((string) $releaseAt) > time()) {
                return null;
            }
        }

        return self::now();
    }

    private static function buildReport(array $attempt, array $paper, bool $admin): array
    {
        $questions = self::buildQuestionReport($attempt);
        $score = $attempt['score'] !== null ? (float) $attempt['score'] : null;

        return [
            'attempt_id' => (int) $attempt['id'],
            'survey_id' => (int) ($attempt['survey_id'] ?? 0),
            'session_id' => (int) $attempt['session_id'],
            'attempt_no' => (int) $attempt['attempt_no'],
            'status' => (string) $attempt['status'],
            'release_status' => self::releaseStatus($attempt, $paper),
            'score' => $score,
            'objective_score' => $attempt['objective_score'] !== null ? (float) $attempt['objective_score'] : null,
            'review_score' => $attempt['review_score'] !== null ? (float) $attempt['review_score'] : null,
            'pass_score' => (float) $paper['pass_score'],
            'total_score' => (float) $paper['total_score'],
            'passed' => $attempt['is_pass'] !== null ? (bool) (int) $attempt['is_pass'] : null,
            'knowledge_accuracy' => $questions['knowledge_accuracy'],
            'details' => $questions['details'],
            'attempts' => self::buildAttemptHistory($attempt),
            'submitted_at' => $attempt['submitted_at'] ?? null,
            'released_at' => $attempt['released_at'] ?? null,
            'cheat_count' => (int) $attempt['cheat_count'],
            'admin' => $admin,
        ];
    }

    private static function releaseStatus(array $attempt, array $paper): string
    {
        if ((string) $attempt['status'] !== 'graded' || $attempt['score'] === null) {
            return 'pending_review';
        }
        if ((string) $paper['result_release'] === 'scheduled' && empty($attempt['released_at'])) {
            return 'scheduled';
        }

        return 'released';
    }

    private static function buildQuestionReport(array $attempt): array
    {
        $surveyId = (int) ($attempt['survey_id'] ?? 0);
        $sessionId = (int) $attempt['session_id'];
        $configs = self::loadQuestionConfigs((int) $attempt['paper_id']);
        $record = self::toArray(Db::table('answer_records')->where('session_id', $sessionId)->find()) ?? [];
        $answersByCode = [];
        foreach (self::answersForRecord((int) ($record['id'] ?? 0), $surveyId) as $row) {
            $answersByCode[$row['question_code']] = $row;
        }
        $reviewScores = [];
        foreach (self::rows(Db::table('exam_review_items')
            ->field('question_id,review_score')
            ->where('attempt_id', (int) $attempt['id'])
            ->select()) as $row) {
            $reviewScores[(int) $row['question_id']] = $row['review_score'] !== null ? (float) $row['review_score'] : null;
        }

        $snapshot = SurveyService::snapshotForSurvey($surveyId, (int) ($attempt['version_id'] ?? 0));
        $questionMap = AnswerValidator::questionMap($snapshot);
        $order = self::decode($attempt['question_order_json'] ?? null);
        if ($order === []) {
            $order = array_keys($configs);
        }

        $details = [];
        $pointStats = [];
        foreach ($order as $key) {
            $question = null;
            $questionId = 0;
            $code = '';
            if (is_int($key)) {
                $questionId = $key;
            } else {
                $code = strtoupper((string) $key);
                $question = $questionMap[$code] ?? null;
                $questionId = $question !== null ? (int) ($question['db_id'] ?? 0) : 0;
            }
            if ($questionId <= 0 || !isset($configs[$questionId])) {
                continue;
            }
            $config = $configs[$questionId];
            if ($code === '') {
                foreach ($questionMap as $candidateCode => $candidate) {
                    if ((int) ($candidate['db_id'] ?? 0) === $questionId) {
                        $code = (string) $candidateCode;
                        $question = $candidate;
                        break;
                    }
                }
            }
            $answer = $answersByCode[$code] ?? [];
            $isCorrect = isset($answer['is_correct']) && $answer['is_correct'] !== null
                ? (bool) (int) $answer['is_correct']
                : null;
            $score = array_key_exists($questionId, $reviewScores)
                ? $reviewScores[$questionId]
                : ($answer['score'] ?? null);

            $details[] = [
                'question_code' => $code,
                'type' => (string) ($question['type'] ?? ''),
                'score' => $score !== null ? (float) $score : null,
                'max_score' => (float) $config['score'],
                'is_correct' => $isCorrect,
                'analysis' => $config['analysis'],
            ];

            foreach ($config['knowledge_points'] as $point) {
                if (!isset($pointStats[$point])) {
                    $pointStats[$point] = ['correct' => 0, 'total' => 0];
                }
                if ($isCorrect !== null) {
                    $pointStats[$point]['total']++;
                    if ($isCorrect) {
                        $pointStats[$point]['correct']++;
                    }
                }
            }
        }

        $accuracy = [];
        foreach ($pointStats as $point => $stats) {
            $accuracy[] = [
                'point' => (string) $point,
                'correct' => $stats['correct'],
                'total' => $stats['total'],
                'rate' => $stats['total'] > 0 ? round($stats['correct'] / $stats['total'], 4) : 0,
            ];
        }

        return ['details' => $details, 'knowledge_accuracy' => $accuracy];
    }

    private static function buildAttemptHistory(array $attempt): array
    {
        $query = Db::table('exam_attempts')
            ->field([
                'exam_attempts.id AS attempt_id',
                'exam_attempts.attempt_no',
                'exam_attempts.status',
                'exam_attempts.score',
                'exam_attempts.is_pass',
                'exam_attempts.submitted_at',
                'exam_attempts.released_at',
            ])
            ->join('answer_sessions', 'answer_sessions.id = exam_attempts.session_id')
            ->join('surveys', 'surveys.id = answer_sessions.survey_id')
            ->where('exam_attempts.paper_id', (int) $attempt['paper_id'])
            ->where('surveys.id', (int) ($attempt['survey_id'] ?? 0))
            ->where('surveys.team_id', (int) ($attempt['team_id'] ?? 0))
            ->whereNull('surveys.deleted_at');

        if (trim((string) ($attempt['trusted_identity'] ?? '')) !== '') {
            $query->where('exam_attempts.trusted_identity', (string) $attempt['trusted_identity']);
        } elseif ((int) ($attempt['user_id'] ?? 0) > 0) {
            $query->where('exam_attempts.user_id', (int) $attempt['user_id']);
        } elseif (trim((string) ($attempt['device_fingerprint'] ?? '')) !== '') {
            $query->where('answer_sessions.device_fingerprint', (string) $attempt['device_fingerprint']);
        } else {
            $query->where('exam_attempts.session_id', (int) $attempt['session_id']);
        }

        $rows = $query->order('exam_attempts.attempt_no', 'asc')->limit(20)->select()->toArray();
        $items = [];
        foreach ($rows as $row) {
            $released = !empty($row['released_at']);
            $items[] = [
                'attempt_id' => (int) $row['attempt_id'],
                'attempt_no' => (int) $row['attempt_no'],
                'status' => (string) $row['status'],
                'submitted_at' => $row['submitted_at'] ?? null,
                'released_at' => $row['released_at'] ?? null,
                'score' => $released && $row['score'] !== null ? (float) $row['score'] : null,
                'passed' => $released && $row['is_pass'] !== null ? (bool) (int) $row['is_pass'] : null,
            ];
        }

        return $items;
    }

    private static function formatReviewAnswer(mixed $text, mixed $json): string
    {
        $payload = self::decode($json);
        $raw = $payload['text'] ?? $payload['html'] ?? $text ?? '';
        if (isset($payload['attachment_ids']) && is_array($payload['attachment_ids'])) {
            $raw = (string) $raw . ' [附件:' . implode(',', self::stringList($payload['attachment_ids'])) . ']';
        }

        return trim(strip_tags(self::stringValue($raw)));
    }

    private static function numeric(mixed $value): ?float
    {
        if (is_bool($value) || !is_scalar($value) || trim((string) $value) === '' || !is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private static function positiveInt(mixed $value): ?int
    {
        $number = self::numeric($value);
        if ($number === null || $number <= 0 || $number != (float) (int) $number) {
            return null;
        }

        return (int) $number;
    }

    private static function datetimeValue(mixed $value): ?string
    {
        if ($value === null || $value === '' || !is_string($value)) {
            return null;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }

    private static function stringList(mixed $value): array
    {
        if (is_scalar($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $result[] = $item;
                }
            }
        }

        return array_values(array_unique($result));
    }

    private static function stringValue(mixed $value): string
    {
        if ($value === null || is_bool($value) || !is_scalar($value)) {
            return '';
        }

        return (string) $value;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null || is_bool($value) || !is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function decode(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return is_array($json) ? $json : [];
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    private static function rows(mixed $collection): array
    {
        if (is_array($collection)) {
            return $collection;
        }
        if (is_object($collection) && method_exists($collection, 'toArray')) {
            return $collection->toArray();
        }

        return [];
    }

    private static function toArray(mixed $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return is_array($row) ? $row : $row->toArray();
    }
}
