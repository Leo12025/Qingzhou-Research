<?php

declare(strict_types=1);

namespace app\controller\api\s;

use app\controller\ApiController;
use app\service\AnswerService;
use app\service\ExamService;
use think\Response;

class Link extends ApiController
{
    public function show(string $hash): Response
    {
        return $this->success(AnswerService::link($hash));
    }

    public function createSession(string $hash): Response
    {
        $credential = ExamService::resolveDeviceCredential(
            $this->request->cookie(ExamService::DEVICE_COOKIE, '')
        );
        $context = [
            'ip' => $this->request->ip(),
            'user_agent' => $this->request->header('User-Agent', ''),
            'device_fingerprint' => $this->request->header('X-Device-Fingerprint', ''),
            'trusted_identity' => $credential['identity'],
        ];
        $session = AnswerService::createSession($hash, $this->request->param(), $context);
        $this->rememberAnswerSession($hash, (string) ($session['session_token'] ?? ''));

        if (!headers_sent()) {
            setcookie(ExamService::DEVICE_COOKIE, $credential['token'], [
                'expires' => time() + 31536000,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            ]);
        }

        return $this->success($session, '会话创建成功', 201);
    }
}
