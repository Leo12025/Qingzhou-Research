<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

final class DashboardService
{
    public static function overview(int $teamId): array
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

        $responseRow = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('COUNT(*) AS cnt')
            ->find();
        $responses = (int) ($responseRow['cnt'] ?? 0);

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
            'responses' => $responses,
            'recent_surveys' => $recent,
        ];
    }
}
