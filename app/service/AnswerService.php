<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

final class AnswerService
{
    public static function link(string $hash): array
    {
        $survey = SurveyService::findByShareHash($hash);
        if ($survey === null || (string) $survey['status'] !== 'collecting') {
            throw ApiException::shareHashNotFound();
        }

        $snapshot = self::snapshot((int) $survey['id'], (int) ($survey['current_version_id'] ?? 0));

        return [
            'survey_id' => (int) $survey['id'],
            'title' => (string) $survey['title'],
            'description' => $survey['description'],
            'type' => (string) $survey['type'],
            'version_id' => (int) ($survey['current_version_id'] ?? 0),
            'version_no' => $snapshot['version_no'] ?? null,
            'settings' => $snapshot['settings'] ?? [],
            'question_count' => count(AnswerValidator::questionMap($snapshot)),
        ];
    }

    public static function createSession(string $hash, array $payload, array $context): array
    {
        $link = self::link($hash);
        $surveyId = (int) $link['survey_id'];
        $token = bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + 7200);

        $channelId = self::resolveChannelId($surveyId, $payload['ch'] ?? null);
        $invitationId = self::resolveInvitationId($surveyId, $payload['invitation_token'] ?? null);

        Db::table('answer_sessions')->insert([
            'survey_id' => $surveyId,
            'version_id' => (int) $link['version_id'],
            'channel_id' => $channelId,
            'invitation_id' => $invitationId,
            'respondent_id' => isset($payload['respondent_id']) ? (int) $payload['respondent_id'] : null,
            'token' => $token,
            'ip' => $context['ip'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'device_fingerprint' => $context['device_fingerprint'] ?? null,
            'status' => 'in_progress',
            'started_at' => $now,
            'updated_at' => $now,
            'expires_at' => $expiresAt,
        ]);

        return [
            'session_token' => $token,
            'survey_id' => $surveyId,
            'version_id' => (int) $link['version_id'],
            'expires_at' => $expiresAt,
        ];
    }

    public static function questions(string $token): array
    {
        $session = self::requireSession($token);
        $snapshot = self::snapshot((int) $session['survey_id'], (int) $session['version_id']);

        return [
            'survey_id' => (int) $session['survey_id'],
            'version_id' => (int) $session['version_id'],
            'version_no' => $snapshot['version_no'] ?? null,
            'groups' => $snapshot['groups'] ?? [],
            'logic' => $snapshot['logic'] ?? [],
            'settings' => $snapshot['settings'] ?? [],
        ];
    }

    public static function saveAnswers(string $token, array $answers): array
    {
        $session = self::requireSession($token);
        $snapshot = self::snapshot((int) $session['survey_id'], (int) $session['version_id']);
        $validated = AnswerValidator::validate($snapshot, $answers, true);

        foreach ($validated as $answer) {
            $questionId = (int) $answer['question_id'];
            if ($questionId <= 0) {
                throw ApiException::validation('题目缺少数据库 ID，请重新发布问卷');
            }

            $stored = self::prepareAnswer($answer, (int) $session['survey_id'], (int) $session['id']);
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

        Db::table('answer_sessions')->where('id', (int) $session['id'])->update([
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return ['saved' => count($validated)];
    }

    public static function submit(string $token, array $answers, string $idempotencyKey, array $context): array
    {
        if ($idempotencyKey === '') {
            throw ApiException::validation('提交答卷必须携带 Idempotency-Key', [
                'idempotency_key' => ['不能为空'],
            ]);
        }

        $session = self::requireSession($token);
        if ((string) $session['status'] === 'submitted') {
            return self::result($token);
        }

        $snapshot = self::snapshot((int) $session['survey_id'], (int) $session['version_id']);
        $validated = AnswerValidator::validate($snapshot, $answers);
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $recordId = Db::table('answer_records')->insertGetId([
                'survey_id' => (int) $session['survey_id'],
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

            Db::table('answers')
                ->where('session_id', (int) $session['id'])
                ->where('record_id', 0)
                ->update(['record_id' => $recordId]);

            Db::table('answer_sessions')->where('id', (int) $session['id'])->update([
                'status' => 'submitted',
                'updated_at' => $now,
            ]);

            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            $existing = Db::table('answer_records')->where('idempotency_key', $idempotencyKey)->find();
            if ($existing === null) {
                throw $exception;
            }
            return self::result($token);
        }

        return self::result($token);
    }

    public static function result(string $token): array
    {
        $session = self::requireSession($token);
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

        return [
            'record_id' => (int) $record['id'],
            'survey_id' => (int) $record['survey_id'],
            'status' => (string) $record['status'],
            'submitted_at' => $record['submitted_at'],
            'score' => $score,
        ];
    }

    private static function requireSession(string $token): array
    {
        $row = Db::table('answer_sessions')->where('token', $token)->find();
        if ($row === null) {
            throw ApiException::shareHashNotFound();
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function snapshot(int $surveyId, int $versionId): array
    {
        $row = null;
        if ($versionId > 0) {
            $row = Db::table('survey_versions')
                ->where('id', $versionId)
                ->where('survey_id', $surveyId)
                ->find();
        }
        if ($row === null) {
            $row = Db::table('surveys')->where('id', $surveyId)->find();
            if ($row === null) {
                throw ApiException::shareHashNotFound();
            }
            $json = $row['draft_json'] ?? null;
        } else {
            $json = $row['snapshot_json'] ?? null;
        }

        $decoded = is_string($json) ? json_decode($json, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    private static function prepareAnswer(array $answer, int $surveyId, int $sessionId): array
    {
        $type = (string) $answer['question_type'];
        $answerJson = $answer['answer_json'];
        $plain = $answer['answer_text'];
        $sensitive = CryptoService::isSensitive($type);
        $cipher = null;
        $masked = null;

        if ($sensitive) {
            $secret = (string) env('APP_KEY', '');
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
            'created_at' => date('Y-m-d H:i:s'),
        ];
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
