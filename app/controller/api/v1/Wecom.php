<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\WecomService;
use think\Response;

final class Wecom extends ApiController
{
    public function callback(int $teamId): Response
    {
        return $this->success(WecomService::callback($teamId, $this->request->param()));
    }

    public function config(): Response
    {
        return $this->success(WecomService::config($this->userId(), $this->teamId()));
    }

    public function saveConfig(): Response
    {
        return $this->success(WecomService::saveConfig(
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function departments(): Response
    {
        return $this->success(WecomService::departments($this->teamId()));
    }

    public function importDirectory(): Response
    {
        return $this->success(WecomService::importDirectory(
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function members(): Response
    {
        return $this->success(WecomService::members($this->teamId()));
    }

    public function bindMember(): Response
    {
        return $this->success(WecomService::bindMember(
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function unbindMember(int $id): Response
    {
        return $this->success(WecomService::unbindMember($this->userId(), $this->teamId(), $id));
    }

    public function messages(): Response
    {
        return $this->success(WecomService::messages($this->teamId(), $this->request->param()));
    }

    public function queueMessage(): Response
    {
        return $this->success(WecomService::queueMessage(
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ), '消息已加入发送队列', 201);
    }

    public function send(int $id): Response
    {
        return $this->success(WecomService::send($this->userId(), $this->teamId(), $id));
    }
}
