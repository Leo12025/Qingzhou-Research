<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\exception\ApiException;
use app\service\AccessService;
use app\service\ExamService;
use think\facade\Db;
use think\Response;

class Exam extends ApiController
{
    public function reviewItems(int $id): Response
    {
        if (!AccessService::canReviewExam($this->userId(), $id)) {
            throw ApiException::authForbidden();
        }
        $result = ExamService::reviewItems($id, $this->teamId());
        Db::table('operation_logs')->insert([
            'user_id' => $this->userId(),
            'survey_id' => $id,
            'action' => 'exam_review_view',
            'target' => 'survey:' . $id,
            'detail_json' => json_encode(['survey_id' => $id], JSON_UNESCAPED_UNICODE),
            'ip' => $this->request->ip(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->success($result);
    }

    public function attempts(int $id): Response
    {
        if (!AccessService::canReviewExam($this->userId(), $id)) {
            throw ApiException::authForbidden();
        }
        $result = ExamService::attempts($id, $this->teamId(), $this->request->param());
        Db::table('operation_logs')->insert([
            'user_id' => $this->userId(),
            'survey_id' => $id,
            'action' => 'exam_attempts_view',
            'target' => 'survey:' . $id,
            'detail_json' => json_encode(['survey_id' => $id], JSON_UNESCAPED_UNICODE),
            'ip' => $this->request->ip(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->success($result);
    }
}
