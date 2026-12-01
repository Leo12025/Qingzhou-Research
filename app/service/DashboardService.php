<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

final class DashboardService
{
    public static function overview(int $teamId): array
    {
        $counts = self::surveyCounts($teamId);
        $responses = self::validResponseCount($teamId);
        $trend = self::responseTrend($teamId, 14);

        $recentRows = Db::table('surveys')
            ->field('id,title,type,status,response_count,updated_at,share_hash')
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->order('updated_at', 'desc')
            ->limit(5)
            ->select()
            ->toArray();

        $recent = array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'type' => (string) $row['type'],
                'status' => (string) $row['status'],
                'response_count' => (int) ($row['response_count'] ?? 0),
                'updated_at' => $row['updated_at'] ?? null,
                'share_url' => '/s/' . $row['share_hash'],
            ];
        }, $recentRows);

        return [
            'counts' => $counts,
            'responses' => [
                'total' => $responses,
                'count' => $responses,
                'trend' => $trend,
            ],
            'trend' => $trend,
            'recent_surveys' => $recent,
        ];
    }

    public static function board(int $teamId, int $days = 14): array
    {
        $days = self::normalizeDays($days);
        $counts = self::surveyCounts($teamId);
        $trend = self::responseTrend($teamId, $days);
        $periodResponses = array_sum(array_column($trend, 'count'));
        $today = count($trend) > 0 ? (int) $trend[count($trend) - 1]['count'] : 0;

        $durationRow = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('AVG(answer_records.duration_sec) AS avg_duration')
            ->find();
        $avgDuration = (int) round((float) ($durationRow['avg_duration'] ?? 0));

        $approvalRows = Db::table('approval_records')
            ->field('status,COUNT(*) AS cnt')
            ->where('team_id', $teamId)
            ->group('status')
            ->select()
            ->toArray();
        $approvals = [
            'pending' => 0,
            'approved' => 0,
            'rejected' => 0,
            'withdrawn' => 0,
        ];
        foreach ($approvalRows as $row) {
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $approvals)) {
                $approvals[$status] += (int) ($row['cnt'] ?? 0);
            }
        }

        $statusLabels = [
            'draft' => '草稿',
            'pending' => '待审批',
            'collecting' => '收集中',
            'paused' => '已暂停',
            'closed' => '已结束',
        ];
        $statusDistribution = [];
        foreach ($counts as $status => $count) {
            if ($status === 'all') {
                continue;
            }
            $statusDistribution[] = [
                'label' => $statusLabels[$status] ?? $status,
                'value' => $count,
            ];
        }

        $typeRows = Db::table('surveys')
            ->field('type,COUNT(*) AS cnt')
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->group('type')
            ->select()
            ->toArray();
        $typeLabels = ['survey' => '问卷', 'exam' => '考试'];
        $typeDistribution = array_map(static function (array $row) use ($typeLabels): array {
            $type = (string) ($row['type'] ?? '');
            return [
                'label' => $typeLabels[$type] ?? ($type !== '' ? $type : '未分类'),
                'value' => (int) ($row['cnt'] ?? 0),
            ];
        }, $typeRows);

        $channelRows = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->join('channels', 'channels.id=answer_records.channel_id', 'LEFT')
            ->field('IFNULL(channels.name, \'直达链接\') AS label,COUNT(*) AS cnt')
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->group('IFNULL(channels.name, \'直达链接\')')
            ->order('cnt', 'desc')
            ->limit(8)
            ->select()
            ->toArray();
        $channels = array_map(static function (array $row): array {
            return [
                'label' => (string) ($row['label'] ?? '未分类'),
                'value' => (int) ($row['cnt'] ?? 0),
            ];
        }, $channelRows);

        $topRows = Db::table('surveys')
            ->field('id,title,type,status,response_count,updated_at,share_hash')
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->order('response_count', 'desc')
            ->order('id', 'desc')
            ->limit(8)
            ->select()
            ->toArray();
        $topSurveys = array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'type' => (string) $row['type'],
                'status' => (string) $row['status'],
                'response_count' => (int) ($row['response_count'] ?? 0),
                'updated_at' => $row['updated_at'] ?? null,
                'share_url' => '/s/' . $row['share_hash'],
            ];
        }, $topRows);

        return [
            'period' => [
                'days' => $days,
                'from' => $trend[0]['date'] ?? date('Y-m-d'),
                'to' => $trend[count($trend) - 1]['date'] ?? date('Y-m-d'),
            ],
            'summary' => [
                'surveys' => (int) ($counts['all'] ?? 0),
                'active_surveys' => (int) ($counts['collecting'] ?? 0),
                'pending_approvals' => $approvals['pending'],
                'responses' => self::validResponseCount($teamId),
                'period_responses' => $periodResponses,
                'today_responses' => $today,
                'avg_daily_responses' => round($periodResponses / $days, 1),
                'avg_duration_sec' => $avgDuration,
            ],
            'approvals' => $approvals,
            'trend' => $trend,
            'survey_status' => $statusDistribution,
            'survey_types' => $typeDistribution,
            'channels' => $channels,
            'top_surveys' => $topSurveys,
        ];
    }

    public static function responseTrend(int $teamId, int $days = 14): array
    {
        $days = self::normalizeDays($days);
        [$start, $end] = self::period($days);

        $rows = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->whereBetween('answer_records.submitted_at', [
                $start->format('Y-m-d 00:00:00'),
                $end->format('Y-m-d 23:59:59'),
            ])
            ->field('DATE(answer_records.submitted_at) AS day,COUNT(*) AS cnt')
            ->group('DATE(answer_records.submitted_at)')
            ->select()
            ->toArray();

        $counts = [];
        foreach ($rows as $row) {
            $day = substr((string) ($row['day'] ?? ''), 0, 10);
            if ($day !== '') {
                $counts[$day] = (int) ($row['cnt'] ?? 0);
            }
        }

        $trend = [];
        for ($index = 0; $index < $days; $index++) {
            $date = $start->modify('+' . $index . ' days')->format('Y-m-d');
            $trend[] = [
                'date' => $date,
                'label' => date('m-d', (int) strtotime($date)),
                'count' => (int) ($counts[$date] ?? 0),
            ];
        }

        return $trend;
    }

    private static function surveyCounts(int $teamId): array
    {
        $counts = [
            'all' => 0,
            'draft' => 0,
            'pending' => 0,
            'collecting' => 0,
            'paused' => 0,
            'closed' => 0,
        ];

        $rows = Db::table('surveys')
            ->field('status,COUNT(*) AS cnt')
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->group('status')
            ->select()
            ->toArray();

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            $count = (int) ($row['cnt'] ?? 0);
            if (array_key_exists($status, $counts)) {
                $counts[$status] += $count;
            }
            $counts['all'] += $count;
        }

        return $counts;
    }

    private static function validResponseCount(int $teamId): int
    {
        $row = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('COUNT(*) AS cnt')
            ->find();

        return (int) ($row['cnt'] ?? 0);
    }

    private static function normalizeDays(int $days): int
    {
        return max(1, min(90, $days > 0 ? $days : 14));
    }

    private static function period(int $days): array
    {
        $end = new \DateTimeImmutable('today');
        $start = $end->modify('-' . ($days - 1) . ' days');

        return [$start, $end];
    }
}
