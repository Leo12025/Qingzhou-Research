<?php

declare(strict_types=1);

namespace app\controller\api\s;

use app\controller\ApiController;
use app\service\AnswerService;
use think\Response;

class Link extends ApiController
{
    public function show(string $hash): Response
    {
        return $this->success(AnswerService::link($hash));
    }

    public function createSession(string $hash): Response
    {
        $context = [
            'ip' => $this->request->ip(),
            'user_agent' => $this->request->header('User-Agent', ''),
            'device_fingerprint' => $this->request->header('X-Device-Fingerprint', ''),
        ];
        $session = AnswerService::createSession($hash, $this->request->param(), $context);

        return $this->success($session, '会话创建成功', 201);
    }
}
