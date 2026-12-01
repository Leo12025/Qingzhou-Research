<?php

declare(strict_types=1);

namespace app\controller\api\s;

use app\controller\ApiController;
use app\service\ExamService;
use think\Response;

class ExamEvent extends ApiController
{
    public function record(string $token = ''): Response
    {
        $type = trim((string) $this->request->param('type', ''));
        $eventId = trim((string) $this->request->param('event_id', ''));

        return $this->success(ExamService::recordEvent($this->answerSessionToken($token), $type, $eventId));
    }
}
