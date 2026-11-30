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

        $userId = (int) $request->api_user_id;
        $cacheKey = 'idem:' . hash('sha256', $userId . '|' . $key);
        $fingerprint = hash('sha256', json_encode([
            'user_id' => $userId,
            'method' => strtoupper($request->method()),
            'path' => $request->pathinfo(),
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
}
