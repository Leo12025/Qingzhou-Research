<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class WebhookService
{
    private const EVENTS = [
        'survey.published',
        'approval.approved',
        'approval.rejected',
        'answer.submitted',
    ];

    public static function index(int $userId, int $teamId): array
    {
        AccessService::assertManager($userId, $teamId);

        $rows = Db::table('webhook_endpoints')
            ->where('team_id', $teamId)
            ->order('id', 'desc')
            ->select()
            ->toArray();

        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'url' => (string) $row['url'],
                'events' => self::decodeArray($row['events_json'] ?? null),
                'status' => (int) ($row['status'] ?? 0),
                'key_version' => (int) ($row['key_version'] ?? 1),
                'secret_configured' => (string) ($row['secret_encrypted'] ?? '') !== '',
                'created_at' => $row['created_at'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }, $rows);
    }

    public static function save(int $userId, int $teamId, int $id, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);

        $existing = null;
        if ($id > 0) {
            $existing = Db::table('webhook_endpoints')->where('id', $id)->where('team_id', $teamId)->find();
            if ($existing === null) {
                throw ApiException::of('NOT_FOUND', 'Webhook 端点不存在', 404);
            }
        }

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ApiException::validation('端点名称不能为空', ['name' => ['不能为空']]);
        }
        $url = trim((string) ($payload['url'] ?? ''));
        self::assertSafeUrl($url);
        $events = self::normalizeEvents($payload['events'] ?? []);
        $status = isset($payload['status']) ? ((int) $payload['status'] === 1 ? 1 : 0) : 1;
        $secret = trim((string) ($payload['secret'] ?? ''));
        if ($existing === null && $secret === '') {
            throw ApiException::validation('Webhook Secret 不能为空', ['secret' => ['不能为空']]);
        }

        $secretEncrypted = $secret !== ''
            ? CryptoService::encrypt($secret, self::appKey())
            : (string) ($existing['secret_encrypted'] ?? '');
        $data = [
            'name' => mb_substr($name, 0, 128),
            'url' => mb_substr($url, 0, 500),
            'secret_encrypted' => $secretEncrypted,
            'key_version' => 1,
            'events_json' => self::encode($events),
            'status' => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($existing === null) {
            $data['team_id'] = $teamId;
            $data['created_at'] = $data['updated_at'];
            $id = (int) Db::table('webhook_endpoints')->insertGetId($data);
            self::audit($userId, $teamId, 'webhook_endpoint_created', ['id' => $id, 'events' => $events]);
        } else {
            Db::table('webhook_endpoints')->where('id', $id)->where('team_id', $teamId)->update($data);
            self::audit($userId, $teamId, 'webhook_endpoint_updated', ['id' => $id, 'events' => $events]);
        }

        return self::endpoint($teamId, $id);
    }

    public static function remove(int $userId, int $teamId, int $id): array
    {
        AccessService::assertManager($userId, $teamId);
        $row = Db::table('webhook_endpoints')->where('id', $id)->where('team_id', $teamId)->find();
        if ($row === null) {
            throw ApiException::of('NOT_FOUND', 'Webhook 端点不存在', 404);
        }

        Db::table('webhook_endpoints')->where('id', $id)->where('team_id', $teamId)->update([
            'status' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::audit($userId, $teamId, 'webhook_endpoint_disabled', ['id' => $id]);

        return ['id' => $id, 'status' => 0];
    }

    public static function deliveries(int $userId, int $teamId, array $query): array
    {
        AccessService::assertManager($userId, $teamId);

        $db = Db::table('webhook_deliveries')
            ->join('webhook_endpoints', 'webhook_endpoints.id=webhook_deliveries.endpoint_id')
            ->field(
                'webhook_deliveries.id,webhook_deliveries.endpoint_id,webhook_deliveries.event,'
                . 'webhook_deliveries.event_id,webhook_deliveries.status,webhook_deliveries.attempts,'
                . 'webhook_deliveries.response_code,webhook_deliveries.error_msg,'
                . 'webhook_deliveries.created_at,webhook_deliveries.delivered_at,'
                . 'webhook_endpoints.name AS endpoint_name'
            )
            ->where('webhook_endpoints.team_id', $teamId);

        $endpointId = (int) ($query['endpoint_id'] ?? 0);
        if ($endpointId > 0) {
            $db->where('webhook_deliveries.endpoint_id', $endpointId);
        }
        $status = trim((string) ($query['status'] ?? ''));
        if (in_array($status, ['pending', 'success', 'failed'], true)) {
            $db->where('webhook_deliveries.status', $status);
        }

        $rows = $db->order('webhook_deliveries.id', 'desc')->limit(100)->select()->toArray();

        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'endpoint_id' => (int) $row['endpoint_id'],
                'endpoint_name' => (string) ($row['endpoint_name'] ?? ''),
                'event' => (string) $row['event'],
                'event_id' => (string) $row['event_id'],
                'status' => (string) $row['status'],
                'attempts' => (int) ($row['attempts'] ?? 0),
                'response_code' => isset($row['response_code']) ? (int) $row['response_code'] : null,
                'error_msg' => (string) ($row['error_msg'] ?? ''),
                'created_at' => $row['created_at'] ?? null,
                'delivered_at' => $row['delivered_at'] ?? null,
            ];
        }, $rows);
    }

    public static function dispatch(
        string $event,
        int $teamId,
        int $surveyId,
        string $eventId,
        array $data
    ): void {
        if (!in_array($event, self::EVENTS, true) || $eventId === '') {
            return;
        }

        $endpoints = Db::table('webhook_endpoints')
            ->where('team_id', $teamId)
            ->where('status', 1)
            ->select()
            ->toArray();
        $timestamp = (string) time();
        $body = self::encode([
            'event' => $event,
            'event_id' => $eventId,
            'timestamp' => (int) $timestamp,
            'data' => array_merge(['survey_id' => $surveyId], $data),
        ]);

        foreach ($endpoints as $endpoint) {
            $events = self::decodeArray($endpoint['events_json'] ?? null);
            if (!in_array($event, $events, true)) {
                continue;
            }
            $endpointId = (int) $endpoint['id'];
            $duplicate = Db::table('webhook_deliveries')
                ->where('endpoint_id', $endpointId)
                ->where('event_id', $eventId)
                ->find();
            if ($duplicate !== null) {
                continue;
            }

            try {
                $deliveryId = (int) Db::table('webhook_deliveries')->insertGetId([
                    'endpoint_id' => $endpointId,
                    'event' => $event,
                    'event_id' => $eventId,
                    'payload_json' => $body,
                    'status' => 'pending',
                    'attempts' => 0,
                    'response_code' => null,
                    'error_msg' => null,
                    'created_at' => date('Y-m-d H:i:s'),
                    'delivered_at' => null,
                ]);
            } catch (\Throwable $exception) {
                if (stripos($exception->getMessage(), 'duplicate') !== false) {
                    continue;
                }
                throw $exception;
            }

            try {
                $secret = CryptoService::decrypt((string) $endpoint['secret_encrypted'], self::appKey());
                $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
                [$status, $code, $error] = self::post((string) $endpoint['url'], $body, [
                    'Content-Type: application/json',
                    'User-Agent: SurveyHub-Webhook/1.0',
                    'X-Webhook-Event: ' . $event,
                    'X-Webhook-Event-Id: ' . $eventId,
                    'X-Webhook-Timestamp: ' . $timestamp,
                    'X-Webhook-Signature: ' . $signature,
                ]);
                Db::table('webhook_deliveries')->where('id', $deliveryId)->update([
                    'status' => $status,
                    'attempts' => 1,
                    'response_code' => $code,
                    'error_msg' => $error === null ? null : mb_substr($error, 0, 500),
                    'delivered_at' => $status === 'success' ? date('Y-m-d H:i:s') : null,
                ]);
            } catch (\Throwable $exception) {
                Db::table('webhook_deliveries')->where('id', $deliveryId)->update([
                    'status' => 'failed',
                    'attempts' => 1,
                    'response_code' => null,
                    'error_msg' => mb_substr($exception->getMessage(), 0, 500),
                    'delivered_at' => null,
                ]);
            }
        }
    }

    private static function endpoint(int $teamId, int $id): array
    {
        $row = Db::table('webhook_endpoints')->where('id', $id)->where('team_id', $teamId)->find();
        if ($row === null) {
            throw ApiException::of('NOT_FOUND', 'Webhook 端点不存在', 404);
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'url' => (string) $row['url'],
            'events' => self::decodeArray($row['events_json'] ?? null),
            'status' => (int) ($row['status'] ?? 0),
        ];
    }

    private static function normalizeEvents(mixed $events): array
    {
        if (is_string($events)) {
            $events = explode(',', $events);
        }
        if (!is_array($events)) {
            $events = [];
        }
        $normalized = array_values(array_unique(array_map('strval', $events)));
        $normalized = array_values(array_filter($normalized, static function (string $event): bool {
            return in_array($event, self::EVENTS, true);
        }));
        if ($normalized === []) {
            throw ApiException::validation('至少选择一个有效事件', [
                'events' => ['可选事件：' . implode(',', self::EVENTS)],
            ]);
        }

        return $normalized;
    }

    private static function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw ApiException::validation('Webhook URL 无效', ['url' => ['地址无效']]);
        }

        $scheme = strtolower((string) $parts['scheme']);
        $production = in_array(strtolower(trim((string) setting('APP_ENV', ''))), ['production', 'prod'], true);
        if (!in_array($scheme, $production ? ['https'] : ['http', 'https'], true)) {
            throw ApiException::validation('Webhook URL 必须使用 HTTPS', ['url' => ['生产环境仅支持 HTTPS']]);
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw ApiException::validation('Webhook URL 不允许包含认证信息', ['url' => ['地址无效']]);
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443], true)) {
            throw ApiException::validation('Webhook URL 端口无效', ['url' => ['仅支持 80/443 端口']]);
        }

        $host = strtolower(trim((string) $parts['host']));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || in_array($host, ['metadata.google.internal', 'instance-data'], true)) {
            throw ApiException::validation('Webhook URL 主机无效', ['url' => ['地址无效']]);
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : (gethostbynamel($host) ?: []);
        if ($ips === []) {
            throw ApiException::validation('Webhook URL 主机无法解析', ['url' => ['地址无效']]);
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw ApiException::validation('Webhook URL 不允许指向内网地址', ['url' => ['地址无效']]);
            }
        }
    }

    private static function post(string $url, string $body, array $headers): array
    {
        $failureMessage = static function (int $code): string {
            return $code > 0 ? '目标返回 HTTP ' . $code : '请求失败';
        };

        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle === false) {
                return ['failed', 0, '无法初始化 HTTP 客户端'];
            }
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            curl_exec($handle);
            $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            if (PHP_VERSION_ID < 80000) {
                curl_close($handle);
            }

            return $code >= 200 && $code < 300
                ? ['success', $code, null]
                : ['failed', $code, $failureMessage($code)];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => 3,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);
        @file_get_contents($url, false, $context);
        $code = 0;
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : [];
        if (is_array($responseHeaders) && isset($responseHeaders[0])
            && preg_match('/HTTP\/\S+\s+(\d+)/', (string) $responseHeaders[0], $matches) === 1) {
            $code = (int) $matches[1];
        }

        return $code >= 200 && $code < 300
            ? ['success', $code, null]
            : ['failed', $code, $failureMessage($code)];
    }

    private static function appKey(): string
    {
        return (string) setting('APP_KEY', '');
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
