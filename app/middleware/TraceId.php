<?php

declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;

class TraceId
{
    public function handle(Request $request, Closure $next)
    {
        $traceId = trim((string) $request->header('X-Trace-Id', ''));
        if ($traceId === '' || strlen($traceId) > 128 || !preg_match('/^[A-Za-z0-9._:-]+$/', $traceId)) {
            $traceId = bin2hex(random_bytes(16));
        }

        $request->trace_id = $traceId;
        $response = $next($request);

        if ($response instanceof Response) {
            $response->header(['X-Trace-Id' => $traceId]);
        }

        return $response;
    }
}
