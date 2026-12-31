<?php

declare(strict_types=1);

namespace app\support;

use think\Response;

final class ApiResponse
{
    public static function success(
        mixed $data = null,
        string $message = 'ok',
        int $status = 200,
        string $traceId = ''
    ): Response {
        return self::json([
            'code' => 'OK',
            'message' => $message,
            'data' => $data,
            'trace_id' => $traceId,
        ], $status, $traceId);
    }

    public static function paginate(
        array $items,
        int $total,
        int $page,
        int $perPage,
        string $traceId = ''
    ): Response {
        return self::json([
            'code' => 'OK',
            'message' => 'ok',
            'data' => [
                'items' => $items,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => $page * $perPage < $total,
            ],
            'trace_id' => $traceId,
        ], 200, $traceId);
    }

    public static function error(
        string $code,
        string $message,
        int $status = 400,
        array $errors = [],
        string $traceId = ''
    ): Response {
        return self::json([
            'code' => $code,
            'message' => $message,
            'errors' => $errors,
            'trace_id' => $traceId,
        ], $status, $traceId);
    }

    private static function json(array $payload, int $status, string $traceId): Response
    {
        $response = Response::create($payload, 'json', $status);
        $headers = [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];
        if ($traceId !== '') {
            $headers['X-Trace-Id'] = $traceId;
        }
        $response->header($headers);

        return $response;
    }
}
