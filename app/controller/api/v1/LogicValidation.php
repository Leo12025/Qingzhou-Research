<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\LogicValidator;
use app\service\SurveyService;
use think\Response;

class LogicValidation extends ApiController
{
    public function check(int $id): Response
    {
        $survey = SurveyService::detail($id, $this->userId(), $this->teamId());
        $payload = $this->request->param();
        $draft = isset($payload['draft']) && is_array($payload['draft'])
            ? $payload['draft']
            : ($survey['draft'] ?? []);

        return $this->success(LogicValidator::validate(is_array($draft) ? $draft : []));
    }
}
