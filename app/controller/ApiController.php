<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\support\ApiResponse;
use think\Response;

abstract class ApiController extends BaseController
{
    protected function traceId(): string
    {
        return (string) $this->request->trace_id;
    }

    protected function userId(): int
    {
        return (int) $this->request->api_user_id;
    }

    protected function teamId(): int
    {
        return (int) $this->request->api_team_id;
    }

    protected function success(mixed $data = null, string $message = 'ok', int $status = 200): Response
    {
        return ApiResponse::success($data, $message, $status, $this->traceId());
    }

    protected function paginate(array $items, int $total, int $page, int $perPage): Response
    {
        return ApiResponse::paginate($items, $total, $page, $perPage, $this->traceId());
    }
}
