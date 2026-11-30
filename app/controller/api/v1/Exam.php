<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\exception\ApiException;
use app\service\AccessService;
use app\service\ExamService;
use think\Response;

class Exam extends ApiController
{
    public function reviewItems(int $id): Response
    {
        if (!AccessService::canViewSurvey($this->userId(), $id)) {
            throw ApiException::authForbidden();
        }

        return $this->success(ExamService::reviewItems($id, $this->teamId()));
    }

    public function attempts(int $id): Response
    {
        if (!AccessService::canViewSurvey($this->userId(), $id)) {
            throw ApiException::authForbidden();
        }

        return $this->success(ExamService::attempts($id, $this->teamId(), $this->request->param()));
    }
}
