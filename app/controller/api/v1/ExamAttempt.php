<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\exception\ApiException;
use app\service\AccessService;
use app\service\ExamService;
use think\Response;

class ExamAttempt extends ApiController
{
    public function grade(int $id): Response
    {
        $surveyId = ExamService::attemptSurveyId($id, $this->teamId());
        if (!AccessService::canEditSurvey($this->userId(), $surveyId)) {
            throw ApiException::authForbidden();
        }
        $items = $this->request->param('items', []);
        if (!is_array($items)) {
            $items = [];
        }

        return $this->success(ExamService::gradeReview($id, $this->userId(), $this->teamId(), $items));
    }

    public function report(int $id): Response
    {
        $surveyId = ExamService::attemptSurveyId($id, $this->teamId());
        if (!AccessService::canViewSurvey($this->userId(), $surveyId)) {
            throw ApiException::authForbidden();
        }

        return $this->success(ExamService::report($id, $this->userId(), $this->teamId()));
    }
}
