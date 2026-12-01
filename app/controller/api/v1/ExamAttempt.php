<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\exception\ApiException;
use app\service\AccessService;
use app\service\ExamService;
use think\facade\Db;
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
        $result = ExamService::gradeReview($id, $this->userId(), $this->teamId(), $items);
        Db::table('operation_logs')->insert([
            'user_id' => $this->userId(),
            'survey_id' => $surveyId,
            'action' => 'exam_grade',
            'target' => 'attempt:' . $id,
            'detail_json' => json_encode([
                'attempt_id' => $id,
                'survey_id' => $surveyId,
                'item_count' => count($items),
            ], JSON_UNESCAPED_UNICODE),
            'ip' => $this->request->ip(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->success($result);
    }

    public function report(int $id): Response
    {
        $surveyId = ExamService::attemptSurveyId($id, $this->teamId());
        if (!AccessService::canReviewExam($this->userId(), $surveyId)) {
            throw ApiException::authForbidden();
        }
        $result = ExamService::report($id, $this->userId(), $this->teamId());
        Db::table('operation_logs')->insert([
            'user_id' => $this->userId(),
            'survey_id' => $surveyId,
            'action' => 'exam_report_view',
            'target' => 'attempt:' . $id,
            'detail_json' => json_encode(['attempt_id' => $id], JSON_UNESCAPED_UNICODE),
            'ip' => $this->request->ip(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->success($result);
    }
}
