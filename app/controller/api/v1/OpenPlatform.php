<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\OpenApiService;
use app\service\WebhookService;
use think\Response;

final class OpenPlatform extends ApiController
{
    public function tokens(): Response
    {
        return $this->success(OpenApiService::index($this->userId(), $this->teamId()));
    }

    public function createToken(): Response
    {
        return $this->success(
            OpenApiService::create($this->userId(), $this->teamId(), $this->request->param()),
            'Token 已创建，请妥善保存',
            201
        );
    }

    public function revokeToken(int $id): Response
    {
        return $this->success(OpenApiService::revoke($this->userId(), $this->teamId(), $id));
    }

    public function endpoints(): Response
    {
        return $this->success(WebhookService::index($this->userId(), $this->teamId()));
    }

    public function saveEndpoint(int $id = 0): Response
    {
        return $this->success(WebhookService::save(
            $this->userId(),
            $this->teamId(),
            $id,
            $this->request->param()
        ));
    }

    public function deleteEndpoint(int $id): Response
    {
        return $this->success(WebhookService::remove($this->userId(), $this->teamId(), $id));
    }

    public function deliveries(): Response
    {
        return $this->success(WebhookService::deliveries($this->userId(), $this->teamId(), $this->request->param()));
    }
}
