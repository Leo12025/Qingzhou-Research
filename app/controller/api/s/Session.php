<?php

declare(strict_types=1);

namespace app\controller\api\s;

use app\controller\ApiController;
use app\exception\ApiException;
use app\service\AnswerService;
use think\file\UploadedFile;
use think\Response;

class Session extends ApiController
{
    public function attachmentSignedUrl(string $token = '', int $id = 0): Response
    {
        return $this->success(AnswerService::attachmentSignedUrl($this->answerSessionToken($token), $id));
    }

    public function uploadSign(string $token = ''): Response
    {
        return $this->success(AnswerService::uploadSign($this->answerSessionToken($token), $this->request->param()));
    }

    public function uploadCallback(string $token = ''): Response
    {
        $file = $this->request->file('file');
        if (!$file instanceof UploadedFile) {
            throw ApiException::validation('缺少上传文件', ['file' => ['请上传文件']]);
        }

        return $this->success(AnswerService::uploadCallback(
            $this->answerSessionToken($token),
            $this->request->param(),
            $file
        ));
    }

    public function questions(string $token = ''): Response
    {
        return $this->success(AnswerService::questions($this->answerSessionToken($token)));
    }

    public function answers(string $token = ''): Response
    {
        return $this->success(AnswerService::draftAnswers($this->answerSessionToken($token)));
    }

    public function saveAnswers(string $token = ''): Response
    {
        $answers = $this->request->param('answers', []);
        if (!is_array($answers)) {
            $answers = [];
        }

        return $this->success(AnswerService::saveAnswers($this->answerSessionToken($token), $answers));
    }

    public function submit(string $token = ''): Response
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

        return $this->success(AnswerService::submit(
            $this->answerSessionToken($token),
            $answers,
            $idempotencyKey,
            $context
        ));
    }

    public function result(string $token = ''): Response
    {
        return $this->success(AnswerService::result($this->answerSessionToken($token)));
    }
}
