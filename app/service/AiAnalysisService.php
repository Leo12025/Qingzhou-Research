<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class AiAnalysisService
{
    private const TASK_TYPES = ['summary', 'trend', 'segments'];

    public static function templates(): array
    {
        return [
            ['type' => 'summary', 'name' => '答卷摘要', 'description' => '汇总回收量、完成率与作答时长'],
            ['type' => 'trend', 'name' => '回收趋势', 'description' => '分析最近 14 天回收变化'],
            ['type' => 'segments', 'name' => '用户洞察', 'description' => '结合行为事件与分群给出建议'],
        ];
    }

    public static function tasks(int $teamId, array $query = []): array
    {
        $db = Db::table('ai_tasks')->where('team_id', $teamId);
        $surveyId = (int) ($query['survey_id'] ?? 0);
        if ($surveyId > 0) {
            $db->where('survey_id', $surveyId);
        }

        return $db->order('id', 'desc')->limit(100)->select()->toArray();
    }

    public static function reports(int $teamId, int $surveyId = 0): array
    {
        $db = Db::table('analysis_reports')->where('team_id', $teamId);
        if ($surveyId > 0) {
            $db->where('survey_id', $surveyId);
        }

        return $db->order('id', 'desc')->limit(100)->select()->toArray();
    }

    private static function effectiveAiConfig(int $teamId): array
    {
        $config = PlatformSettingsService::aiConfig($teamId);
        if (empty($config['enabled'])) {
            throw ApiException::of('AI_DISABLED', '当前团队未启用 AI 分析', 403);
        }
        if ((string) $config['provider'] === 'external') {
            if (empty($config['allow_external'])) {
                throw ApiException::of('AI_DISABLED', '平台未允许使用外部 AI 服务', 403);
            }
            if (trim((string) $config['base_url']) === '' || trim((string) $config['api_key']) === '') {
                throw ApiException::of('AI_DISABLED', '外部 AI 服务尚未配置完整', 403);
            }
        }

        return $config;
    }

    public static function createTask(int $userId, int $teamId, array $payload): array
    {
        $surveyId = (int) ($payload['survey_id'] ?? 0);
        $type = trim((string) ($payload['type'] ?? 'summary'));
        if (!in_array($type, self::TASK_TYPES, true)) {
            throw ApiException::validation('分析类型无效', ['type' => ['可选值：' . implode('/', self::TASK_TYPES)]]);
        }
        $survey = Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find();
        if ($survey === null) {
            throw ApiException::validation('问卷不存在', ['survey_id' => ['无效']]);
        }

        $key = trim((string) ($payload['idempotency_key'] ?? ''));
        if ($key === '') {
            $key = $type . ':survey:' . $surveyId . ':' . date('Y-m-d');
        }
        $existing = Db::table('ai_tasks')
            ->where('team_id', $teamId)
            ->where('idempotency_key', $key)
            ->find();
        if ($existing !== null) {
            return is_array($existing) ? $existing : $existing->toArray();
        }

        $config = self::effectiveAiConfig($teamId);
        $quota = max(0, (int) $config['quota_per_day']);
        if ($quota > 0) {
            $used = Db::table('ai_tasks')
                ->where('team_id', $teamId)
                ->where('created_at', '>=', date('Y-m-d 00:00:00'))
                ->count();
            if ($used >= $quota) {
                throw ApiException::of('AI_QUOTA_EXCEEDED', '今日 AI 分析配额已用完', 429);
            }
        }

        $stats = SurveyStatsService::stats($surveyId, $userId, $teamId, ['status' => 'valid']);
        $overview = $stats['overview'] ?? [];
        $input = [
            'survey' => [
                'id' => (int) $survey['id'],
                'title' => (string) $survey['title'],
                'type' => (string) $survey['type'],
            ],
            'overview' => [
                'response_count' => (int) ($overview['response_count'] ?? 0),
                'completion_rate' => (float) ($overview['completion_rate'] ?? 0),
                'avg_duration_sec' => (int) ($overview['avg_duration_sec'] ?? 0),
            ],
            'trend' => array_slice($stats['trend'] ?? [], -14),
            'question_count' => count($stats['questions'] ?? []),
            'ai' => [
                'provider' => (string) $config['provider'],
                'model' => (string) $config['model'],
                'timeout_ms' => (int) $config['timeout_ms'],
                'quota_per_day' => (int) $config['quota_per_day'],
                'allow_external' => (bool) $config['allow_external'],
            ],
        ];

        $id = (int) Db::table('ai_tasks')->insertGetId([
            'team_id' => $teamId,
            'survey_id' => $surveyId,
            'user_id' => $userId,
            'provider_id' => mb_substr(
                (string) $config['provider'] . ':' . ((string) $config['model'] !== '' ? (string) $config['model'] : 'local-rules'),
                0,
                64
            ),
            'template_id' => null,
            'type' => $type,
            'input_json' => self::encode($input),
            'output_json' => null,
            'status' => 'pending',
            'tokens_in' => 0,
            'tokens_out' => 0,
            'cost' => 0,
            'latency_ms' => 0,
            'error_msg' => null,
            'idempotency_key' => $key,
            'created_at' => date('Y-m-d H:i:s'),
            'finished_at' => null,
        ]);

        return self::task($teamId, $id);
    }

    public static function runTask(int $userId, int $teamId, int $id): array
    {
        $task = self::task($teamId, $id);
        if ((string) $task['status'] === 'success') {
            $report = Db::table('analysis_reports')
                ->where('team_id', $teamId)
                ->where('task_id', $id)
                ->find();
            return [
                'task' => $task,
                'report' => $report === null ? null : (is_array($report) ? $report : $report->toArray()),
            ];
        }

        $input = json_decode((string) $task['input_json'], true);
        if (!is_array($input)) {
            throw ApiException::surveyStateConflict('分析任务输入无效');
        }
        $config = self::effectiveAiConfig($teamId);
        $started = microtime(true);
        $output = self::analyze((string) $task['type'], $input, $teamId, $config);
        $finishedAt = date('Y-m-d H:i:s');
        $latency = (int) round((microtime(true) - $started) * 1000);
        if ($latency > (int) $config['timeout_ms']) {
            throw ApiException::of('AI_TIMEOUT', 'AI 分析超过配置的超时时间', 504);
        }

        Db::startTrans();
        try {
            Db::table('ai_tasks')->where('id', $id)->where('team_id', $teamId)->update([
                'status' => 'success',
                'output_json' => self::encode($output),
                'latency_ms' => $latency,
                'error_msg' => null,
                'finished_at' => $finishedAt,
            ]);
            $reportId = (int) Db::table('analysis_reports')->insertGetId([
                'team_id' => $teamId,
                'survey_id' => isset($task['survey_id']) ? (int) $task['survey_id'] : null,
                'task_id' => $id,
                'type' => (string) $task['type'],
                'title' => (string) ($output['title'] ?? '智能分析报告'),
                'content_json' => self::encode($output),
                'created_by' => $userId,
                'created_at' => $finishedAt,
            ]);
            Db::commit();
        } catch (\Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => isset($task['survey_id']) ? (int) $task['survey_id'] : null,
            'action' => 'ai_task_completed',
            'target' => 'ai_task:' . $id,
            'detail_json' => self::encode(['report_id' => $reportId, 'type' => (string) $task['type']]),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'task' => self::task($teamId, $id),
            'report' => Db::table('analysis_reports')->where('id', $reportId)->find(),
        ];
    }

    public static function recordEvent(int $teamId, array $payload): array
    {
        $eventId = trim((string) ($payload['event_id'] ?? ''));
        $eventName = trim((string) ($payload['event_name'] ?? ''));
        if ($eventId === '' || $eventName === '') {
            throw ApiException::validation('event_id 与 event_name 不能为空');
        }
        $duplicate = Db::table('user_events')->where('team_id', $teamId)->where('event_id', $eventId)->find();
        if ($duplicate !== null) {
            return is_array($duplicate) ? $duplicate : $duplicate->toArray();
        }

        $externalId = trim((string) ($payload['external_id'] ?? ''));
        $loginUserId = (int) ($payload['login_user_id'] ?? 0);
        $deviceId = trim((string) ($payload['device_id'] ?? ''));
        $profileId = null;
        if ($externalId !== '' || $loginUserId > 0 || $deviceId !== '') {
            $query = Db::table('user_profiles')->where('team_id', $teamId);
            if ($externalId !== '') {
                $query->where('external_id', $externalId);
            } elseif ($loginUserId > 0) {
                $query->where('login_user_id', $loginUserId);
            } else {
                $query->where('device_id', $deviceId);
            }
            $profile = $query->find();
            if ($profile === null) {
                $profileId = (int) Db::table('user_profiles')->insertGetId([
                    'team_id' => $teamId,
                    'external_id' => $externalId !== '' ? $externalId : null,
                    'login_user_id' => $loginUserId > 0 ? $loginUserId : null,
                    'device_id' => $deviceId !== '' ? $deviceId : null,
                    'name' => isset($payload['name']) ? mb_substr(trim((string) $payload['name']), 0, 128) : null,
                    'email' => isset($payload['email']) ? mb_substr(trim((string) $payload['email']), 0, 128) : null,
                    'phone' => isset($payload['phone']) ? mb_substr(trim((string) $payload['phone']), 0, 32) : null,
                    'attributes_json' => self::encode(is_array($payload['attributes'] ?? null) ? $payload['attributes'] : []),
                    'tags_json' => self::encode([]),
                    'last_active_at' => date('Y-m-d H:i:s'),
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } else {
                $profileId = (int) $profile['id'];
                Db::table('user_profiles')->where('id', $profileId)->update([
                    'last_active_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        }

        $id = (int) Db::table('user_events')->insertGetId([
            'team_id' => $teamId,
            'profile_id' => $profileId,
            'survey_id' => (int) ($payload['survey_id'] ?? 0) > 0 ? (int) $payload['survey_id'] : null,
            'session_id' => (int) ($payload['session_id'] ?? 0) > 0 ? (int) $payload['session_id'] : null,
            'event_id' => mb_substr($eventId, 0, 64),
            'event_name' => mb_substr($eventName, 0, 64),
            'properties_json' => self::encode(is_array($payload['properties'] ?? null) ? $payload['properties'] : []),
            'event_time' => date('Y-m-d H:i:s'),
            'received_at' => date('Y-m-d H:i:s'),
        ]);

        return ['id' => $id, 'event_id' => $eventId, 'profile_id' => $profileId];
    }

    public static function insights(int $teamId): array
    {
        $profileCount = (int) Db::table('user_profiles')->where('team_id', $teamId)->count();
        $eventCount = (int) Db::table('user_events')->where('team_id', $teamId)->count();
        $eventRows = Db::table('user_events')
            ->field('event_name,COUNT(*) AS cnt')
            ->where('team_id', $teamId)
            ->group('event_name')
            ->order('cnt', 'desc')
            ->limit(10)
            ->select()
            ->toArray();
        $events = array_map(static function (array $row): array {
            return [
                'label' => (string) $row['event_name'],
                'value' => (int) $row['cnt'],
            ];
        }, $eventRows);

        $segments = Db::table('segments')
            ->field('id,name,type,member_count,updated_at')
            ->where('team_id', $teamId)
            ->order('id', 'desc')
            ->limit(20)
            ->select()
            ->toArray();

        return [
            'profile_count' => $profileCount,
            'event_count' => $eventCount,
            'top_events' => $events,
            'segments' => $segments,
        ];
    }

    private static function analyze(string $type, array $input, int $teamId, ?array $config = null): array
    {
        $config = $config ?? PlatformSettingsService::aiConfig($teamId);
        $survey = $input['survey'] ?? [];
        $overview = $input['overview'] ?? [];
        $responses = (int) ($overview['response_count'] ?? 0);
        $completion = round((float) ($overview['completion_rate'] ?? 0), 2);
        $duration = (int) ($overview['avg_duration_sec'] ?? 0);
        $insights = self::insights($teamId);

        $highlights = [
            '累计回收 ' . $responses . ' 份有效答卷',
            '问卷完成率 ' . $completion . '%',
            '平均作答时长 ' . $duration . ' 秒',
        ];
        $recommendations = [];
        if ($responses === 0) {
            $recommendations[] = '当前没有有效答卷，建议通过企微投放或渠道短链扩大触达。';
        }
        if ($completion > 0 && $completion < 70) {
            $recommendations[] = '完成率低于 70%，可检查题目数量与逻辑跳转是否过长。';
        }
        if ($duration > 600) {
            $recommendations[] = '平均作答时长超过 10 分钟，建议拆分题目或设置进度提示。';
        }
        if ($insights['event_count'] === 0) {
            $recommendations[] = '行为事件较少，建议接入浏览、提交和分享事件以完善用户洞察。';
        }
        if ($recommendations === []) {
            $recommendations[] = '当前指标稳定，可继续观察趋势变化并沉淀高价值用户分群。';
        }

        if ($type === 'trend') {
            $trend = $input['trend'] ?? [];
            $peak = null;
            foreach ($trend as $point) {
                if (is_array($point) && (int) ($point['count'] ?? 0) > 0
                    && ($peak === null || (int) $point['count'] > (int) $peak['count'])) {
                    $peak = $point;
                }
            }
            if ($peak !== null) {
                $highlights[] = '回收高峰出现在 ' . (string) ($peak['date'] ?? '') . '（' . (int) $peak['count'] . ' 份）';
            }
        }
        if ($type === 'segments') {
            $highlights[] = '已记录 ' . $insights['profile_count'] . ' 个用户画像、' . $insights['event_count'] . ' 条行为事件';
        }

        $titles = [
            'summary' => '答卷摘要分析',
            'trend' => '回收趋势分析',
            'segments' => '用户洞察分析',
        ];
        $provider = (string) $config['provider'];
        $model = trim((string) $config['model']);
        $summary = $provider === 'external' && $model !== ''
            ? '基于问卷统计、团队事件与外部 AI 配置（' . $model . '）生成的本地规则分析结果。'
            : '基于问卷统计与团队事件数据的本地规则分析结果。';

        return [
            'title' => ($titles[$type] ?? '智能分析') . ' · ' . (string) ($survey['title'] ?? '问卷'),
            'type' => $type,
            'summary' => $summary,
            'config' => [
                'provider' => $provider,
                'model' => $model,
                'timeout_ms' => (int) $config['timeout_ms'],
                'quota_per_day' => (int) $config['quota_per_day'],
                'allow_external' => (bool) $config['allow_external'],
                'trust_method' => (string) $config['trust_method'],
            ],
            'highlights' => $highlights,
            'recommendations' => $recommendations,
            'metrics' => [
                'response_count' => $responses,
                'completion_rate' => $completion,
                'avg_duration_sec' => $duration,
                'profile_count' => $insights['profile_count'],
                'event_count' => $insights['event_count'],
            ],
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    private static function task(int $teamId, int $id): array
    {
        $row = Db::table('ai_tasks')->where('id', $id)->where('team_id', $teamId)->find();
        if ($row === null) {
            throw ApiException::of('NOT_FOUND', '分析任务不存在', 404);
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
