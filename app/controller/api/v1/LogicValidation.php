<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\exception\ApiException;
use app\service\AnswerValidator;
use app\service\DraftValidator;
use app\service\LogicEvaluator;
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

    public function preview(int $id): Response
    {
        $survey = SurveyService::detail($id, $this->userId(), $this->teamId());
        $payload = $this->request->param();
        $draft = isset($payload['draft']) && is_array($payload['draft'])
            ? $payload['draft']
            : ($survey['draft'] ?? []);
        $answers = isset($payload['answers']) && is_array($payload['answers'])
            ? $payload['answers']
            : [];

        try {
            $normalized = DraftValidator::normalize(is_array($draft) ? $draft : []);
        } catch (ApiException $error) {
            return $this->success(['errors' => $error->errors, 'logic' => LogicValidator::validate(is_array($draft) ? $draft : [])]);
        }

        return $this->success([
            'logic' => LogicValidator::validate($normalized),
            'evaluation' => LogicEvaluator::preview($normalized, $answers),
        ]);
    }

    public function answers(int $id): Response
    {
        $survey = SurveyService::detail($id, $this->userId(), $this->teamId());
        $payload = $this->request->param();
        $draft = isset($payload['draft']) && is_array($payload['draft'])
            ? $payload['draft']
            : ($survey['draft'] ?? []);
        $answers = isset($payload['answers']) && is_array($payload['answers'])
            ? $payload['answers']
            : [];

        try {
            $normalized = DraftValidator::normalize(is_array($draft) ? $draft : []);
        } catch (ApiException $error) {
            return $this->success(['errors' => $error->errors, 'validated' => []]);
        }

        $visibility = LogicEvaluator::evaluate($normalized, $answers);
        $answers = LogicEvaluator::filterAnswers($answers, $visibility);

        return $this->success(AnswerValidator::check($normalized, $answers, false, $visibility['hidden_question_codes']));
    }
}
