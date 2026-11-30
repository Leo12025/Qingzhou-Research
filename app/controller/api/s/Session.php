<?php

declare(strict_types=1);

namespace app\controller\api\s;

use app\controller\ApiController;
use app\service\AnswerService;
use think\Response;

class Session extends ApiController
{
    public function attachmentSignedUrl(string $token, int $id): Response
    {
        return $this->success(AnswerService::attachmentSignedUrl($token, $id));
    }

    public function questions(string $token): Response
    {
        return $this->success(AnswerService::questions($token));
    }

    public function answers(string $token): Response
    {
        return $this->success(AnswerService::draftAnswers($token));
    }

    public function saveAnswers(string $token): Response
    {
        $answers = $this->request->param('answers', []);
        if (!is_array($answers)) {
            $answers = [];
        }

        return $this->success(AnswerService::saveAnswers($token, $answers));
    }

    public function submit(string $token): Response
    {
        $payload = $this->request->param();
        $answers = $payload['answers'] ?? [];
        if (!is_array($answers)) {
            $answers = [];
        }

        $context = [
            'ip' => $this->request->ip(),
            'user_agent' => $this->request->header('User-Agent', ''),
            'device_fingerprint' => $this->request->header('X-Device-Fingerprint', ''),
            'region' => $payload['region'] ?? [],
        ];
        $idempotencyKey = trim((string) $this->request->header('Idempotency-Key', ''));

        return $this->success(AnswerService::submit($token, $answers, $idempotencyKey, $context));
    }

    public function result(string $token): Response
    {
        return $this->success(AnswerService::result($token));
    }
}
