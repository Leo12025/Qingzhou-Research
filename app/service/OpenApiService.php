<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use think\Request;

final class OpenApiService
{
    private const SCOPES = ['surveys:read', 'stats:read', 'responses:read'];

    public static function index(int $userId, int $teamId): array
    {
        AccessService::assertManager($userId, $teamId);

        $rows = Db::table('api_tokens')
            ->where('team_id', $teamId)
            ->order('id', 'desc')
            ->select()
            ->toArray();

        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'fingerprint' => substr((string) $row['token_hash'], 0, 12),
                'scopes' => self::decodeArray($row['scopes_json'] ?? null),
                'expired_at' => $row['expired_at'] ?? null,
                'last_used_at' => $row['last_used_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'active' => self::isActive($row),
            ];
        }, $rows);
    }

    public static function create(int $userId, int $teamId, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ApiException::validation('Token 名称不能为空', ['name' => ['不能为空']]);
        }
        $scopes = self::normalizeScopes($payload['scopes'] ?? ['surveys:read']);
        $expiredAt = self::expiry($payload['expires_in_days'] ?? null);
        $token = 'sk_' . bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');

        $id = (int) Db::table('api_tokens')->insertGetId([
            'team_id' => $teamId,
            'name' => mb_substr($name, 0, 128),
            'token_hash' => hash('sha256', $token),
            'scopes_json' => self::encode($scopes),
            'expired_at' => $expiredAt,
            'last_used_at' => null,
            'created_at' => $now,
        ]);

        self::audit($userId, $teamId, 'api_token_created', ['id' => $id, 'scopes' => $scopes]);

        return [
            'id' => $id,
            'name' => mb_substr($name, 0, 128),
            'token' => $token,
            'scopes' => $scopes,
            'expired_at' => $expiredAt,
            'created_at' => $now,
        ];
    }

    public static function revoke(int $userId, int $teamId, int $id): array
    {
        AccessService::assertManager($userId, $teamId);
        $row = Db::table('api_tokens')->where('id', $id)->where('team_id', $teamId)->find();
        if ($row === null) {
            throw ApiException::of('NOT_FOUND', 'Token 不存在', 404);
        }

        $now = date('Y-m-d H:i:s');
        Db::table('api_tokens')->where('id', $id)->where('team_id', $teamId)->update([
            'expired_at' => $now,
        ]);
        self::audit($userId, $teamId, 'api_token_revoked', ['id' => $id]);

        return ['id' => $id, 'revoked_at' => $now];
    }

    public static function authenticate(Request $request, string $scope): array
    {
        $authorization = trim((string) $request->header('Authorization', ''));
        $raw = str_starts_with($authorization, 'Bearer ')
            ? trim(substr($authorization, 7))
            : trim((string) $request->header('X-Api-Key', ''));
        if ($raw === '') {
            throw ApiException::authForbidden();
        }

        $row = Db::table('api_tokens')
            ->where('token_hash', hash('sha256', $raw))
            ->find();
        if ($row === null || !self::isActive($row)) {
            throw ApiException::of('AUTH_FORBIDDEN', 'API Token 无效或已过期', 403);
        }

        $scopes = self::decodeArray($row['scopes_json'] ?? null);
        if (!in_array('*', $scopes, true) && !in_array($scope, $scopes, true)) {
            throw ApiException::of('AUTH_FORBIDDEN', 'API Token 缺少所需权限：' . $scope, 403);
        }

        Db::table('api_tokens')->where('id', (int) $row['id'])->update([
            'last_used_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'id' => (int) $row['id'],
            'team_id' => (int) $row['team_id'],
            'scopes' => $scopes,
        ];
    }

    public static function surveys(int $teamId, array $query): array
    {
        $allowed = ['collecting', 'paused', 'closed'];
        $status = trim((string) ($query['status'] ?? ''));
        if ($status !== '' && !in_array($status, $allowed, true)) {
            throw ApiException::validation('status 参数无效', ['status' => ['可选值：collecting/paused/closed']]);
        }

        $db = Db::table('surveys')
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->whereIn('status', $status !== '' ? [$status] : $allowed);
        $total = (clone $db)->count();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));
        $rows = $db->field('id,title,type,status,description,response_count,published_at,share_hash,updated_at')
            ->order('id', 'desc')
            ->page($page, $perPage)
            ->select()
            ->toArray();

        return [
            'items' => array_map(static function (array $row): array {
                return [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'type' => (string) $row['type'],
                    'status' => (string) $row['status'],
                    'description' => $row['description'] ?? null,
                    'response_count' => (int) ($row['response_count'] ?? 0),
                    'published_at' => $row['published_at'] ?? null,
                    'share_url' => '/s/' . $row['share_hash'],
                    'updated_at' => $row['updated_at'] ?? null,
                ];
            }, $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => $page * $perPage < $total,
        ];
    }

    public static function stats(int $teamId, int $surveyId): array
    {
        $survey = self::survey($teamId, $surveyId);

        $rows = Db::table('answer_records')
            ->where('survey_id', $surveyId)
            ->field('status,COUNT(*) AS cnt')
            ->group('status')
            ->select()
            ->toArray();
        $counts = ['valid' => 0, 'invalid' => 0];
        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $counts)) {
                $counts[$status] += (int) ($row['cnt'] ?? 0);
            }
        }

        $durationRow = Db::table('answer_records')
            ->where('survey_id', $surveyId)
            ->field('AVG(duration_sec) AS avg_duration')
            ->find();

        return [
            'survey' => [
                'id' => (int) $survey['id'],
                'title' => (string) $survey['title'],
                'type' => (string) $survey['type'],
                'status' => (string) $survey['status'],
            ],
            'overview' => [
                'response_count' => $counts['valid'],
                'valid' => $counts['valid'],
                'invalid' => $counts['invalid'],
                'avg_duration_sec' => (int) round((float) ($durationRow['avg_duration'] ?? 0)),
            ],
            'trend' => self::surveyTrend($surveyId, 14),
        ];
    }

    public static function responses(int $teamId, int $surveyId, array $query): array
    {
        self::survey($teamId, $surveyId);

        $db = Db::table('answer_records')
            ->where('survey_id', $surveyId)
            ->where('status', 'valid');
        $total = (clone $db)->count();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));
        $rows = $db->field('id,submitted_at,duration_sec,channel_id,region_json,status')
            ->order('submitted_at', 'desc')
            ->order('id', 'desc')
            ->page($page, $perPage)
            ->select()
            ->toArray();

        return [
            'items' => array_map(static function (array $row): array {
                $region = json_decode((string) ($row['region_json'] ?? ''), true);
                return [
                    'id' => (int) $row['id'],
                    'submitted_at' => $row['submitted_at'] ?? null,
                    'duration_sec' => (int) ($row['duration_sec'] ?? 0),
                    'channel_id' => isset($row['channel_id']) ? (int) $row['channel_id'] : null,
                    'region' => is_array($region) ? $region : [],
                    'status' => (string) ($row['status'] ?? ''),
                ];
            }, $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => $page * $perPage < $total,
        ];
    }

    private static function survey(int $teamId, int $surveyId): array
    {
        $row = Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find();
        if ($row === null) {
            throw ApiException::of('NOT_FOUND', '问卷不存在', 404);
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function surveyTrend(int $surveyId, int $days): array
    {
        $end = new \DateTimeImmutable('today');
        $start = $end->modify('-' . ($days - 1) . ' days');
        $rows = Db::table('answer_records')
            ->where('survey_id', $surveyId)
            ->where('status', 'valid')
            ->whereBetween('submitted_at', [
                $start->format('Y-m-d 00:00:00'),
                $end->format('Y-m-d 23:59:59'),
            ])
            ->field('DATE(submitted_at) AS day,COUNT(*) AS cnt')
            ->group('DATE(submitted_at)')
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

    private static function normalizeScopes(mixed $scopes): array
    {
        if (is_string($scopes)) {
            $scopes = explode(',', $scopes);
        }
        if (!is_array($scopes)) {
            $scopes = [];
        }
        $normalized = array_values(array_unique(array_map('strval', $scopes)));
        $normalized = array_values(array_filter($normalized, static function (string $scope): bool {
            return in_array($scope, self::SCOPES, true) || $scope === '*';
        }));

        return $normalized !== [] ? $normalized : ['surveys:read'];
    }

    private static function expiry(mixed $days): ?string
    {
        if ($days === null || $days === '') {
            return null;
        }
        $days = (int) $days;
        if ($days < 1 || $days > 365) {
            throw ApiException::validation('有效期天数必须在 1 到 365 之间', [
                'expires_in_days' => ['取值范围：1-365'],
            ]);
        }

        return date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
    }

    private static function isActive(array $row): bool
    {
        $expiredAt = (string) ($row['expired_at'] ?? '');
        return $expiredAt === '' || strtotime($expiredAt) > time();
    }

    private static function decodeArray(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : (is_array($value) ? $value : []);
        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function audit(int $userId, int $teamId, string $action, array $detail): void
    {
        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => null,
            'action' => $action,
            'target' => 'team:' . $teamId,
            'detail_json' => self::encode($detail),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
