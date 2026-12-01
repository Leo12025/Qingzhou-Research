<?php

declare(strict_types=1);

namespace app\middleware;

use app\exception\ApiException;
use Closure;
use think\facade\Cache;
use think\Request;
use think\Response;

class Idempotency
{
    private const TTL = 86400;

    public function handle(Request $request, Closure $next)
    {
        if (!in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '') {
            return $next($request);
        }

        if (!preg_match('/^[A-Za-z0-9._-]{8,128}$/', $key)) {
            throw ApiException::validation('Idempotency-Key 格式不合法', [
                'idempotency_key' => ['需为 8~128 位字母、数字、点、下划线或短横线'],
            ]);
        }

        $path = strtolower(trim($request->pathinfo(), '/'));
        $scope = self::scope($request);
        $cacheKey = 'idem:' . hash('sha256', $scope . '|' . strtoupper($request->method()) . '|' . $path . '|' . $key);
        $fingerprint = hash('sha256', (string) json_encode([
            'scope' => $scope,
            'method' => strtoupper($request->method()),
            'path' => $path,
            'query' => $request->get(),
            'team' => trim((string) $request->header('X-Team-Id', '')),
            'body' => $request->getContent(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['fingerprint'], $cached['status'], $cached['data'])) {
            if ($cached['fingerprint'] !== $fingerprint) {
                throw ApiException::idempotencyConflict();
            }

            $replayed = Response::create($cached['data'], 'json', (int) $cached['status']);
            $replayed->header([
                'Idempotency-Replayed' => 'true',
                'X-Trace-Id' => (string) $request->trace_id,
            ]);

            return $replayed;
        }

        $response = $next($request);
        if ($response instanceof Response) {
            Cache::set($cacheKey, [
                'fingerprint' => $fingerprint,
                'status' => $response->getCode(),
                'data' => $response->getData(),
            ], self::TTL);
        }

        return $response;
    }

    private static function scope(Request $request): string
    {
        $userId = (int) $request->api_user_id;
        if ($userId > 0) {
            return 'user:' . $userId;
        }

        $path = strtolower(trim($request->pathinfo(), '/'));
        if (preg_match('#(?:^|/)sessions/([^/]+)#', $path, $matches) === 1) {
            return 'session:' . $matches[1];
        }

        $fingerprint = trim((string) $request->header('X-Device-Fingerprint', ''));
        if ($fingerprint !== '') {
            return 'device:' . $fingerprint . '|ip:' . $request->ip();
        }

        $userAgent = hash('sha256', trim((string) $request->header('User-Agent', '')));
        if (preg_match('#^api/s/links/([^/]+)/sessions$#', $path, $matches) === 1) {
            return 'link:' . strtolower($matches[1]) . '|ip:' . $request->ip() . '|ua:' . $userAgent;
        }

        return 'anon:' . hash('sha256', $request->ip() . '|' . $userAgent);
    }
}
