<?php

declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;

class Cors
{
    public function handle(Request $request, Closure $next)
    {
        $origin = trim((string) $request->header('Origin', ''));
        $allowed = self::isAllowedOrigin($origin, $request);

        $isPreflight = strtoupper($request->method()) === 'OPTIONS';
        $response = $isPreflight
            ? Response::create('', 'html', 204)
            : $next($request);

        if ($response instanceof Response) {
            $headers = [
                'Vary' => 'Origin, Cookie, X-Share-Hash, X-Answer-Session',
            ];
            if ($allowed && $origin !== '') {
                $headers['Access-Control-Allow-Origin'] = $origin;
                $headers['Access-Control-Allow-Credentials'] = 'true';
                $headers['Access-Control-Expose-Headers'] = 'X-Trace-Id,Idempotency-Replayed';
            }
            if ($isPreflight) {
                $headers['Access-Control-Allow-Methods'] = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
                $headers['Access-Control-Allow-Headers'] =
                    'Authorization,Content-Type,Idempotency-Key,X-Trace-Id,X-Team-Id,X-Device-Fingerprint,X-Share-Hash,X-Answer-Session,Origin';
                $headers['Access-Control-Max-Age'] = '86400';
            }
            $response->header($headers);
        }

        return $response;
    }

    private static function isAllowedOrigin(string $origin, Request $request): bool
    {
        if ($origin === '') {
            return true;
        }

        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        if (!in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower((string) $parts['host']);
        $requestHost = strtolower((string) preg_replace('/:\d+$/', '', (string) $request->host()));
        if ($host !== '' && $host === $requestHost) {
            return true;
        }

        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }
}
