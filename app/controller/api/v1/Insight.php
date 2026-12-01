<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\AiAnalysisService;
use app\service\TrustChainService;
use think\Response;

final class Insight extends ApiController
{
    public function chain(int $id): Response
    {
        return $this->success(TrustChainService::chain($this->teamId(), $id));
    }

    public function anchor(int $id): Response
    {
        return $this->success(TrustChainService::anchor(
            $this->userId(),
            $this->teamId(),
            $id,
            $this->request->param()
        ));
    }

    public function templates(): Response
    {
        return $this->success(AiAnalysisService::templates());
    }

    public function tasks(): Response
    {
        return $this->success(AiAnalysisService::tasks($this->teamId(), $this->request->param()));
    }

    public function createTask(): Response
    {
        $payload = $this->request->param();
        $payload['survey_id'] = (int) ($payload['survey_id'] ?? 0);

        return $this->success(
            AiAnalysisService::createTask($this->userId(), $this->teamId(), $payload),
            '分析任务已创建',
            201
        );
    }

    public function runTask(int $id): Response
    {
        return $this->success(AiAnalysisService::runTask($this->userId(), $this->teamId(), $id));
    }

    public function reports(): Response
    {
        return $this->success(AiAnalysisService::reports(
            $this->teamId(),
            (int) $this->request->param('survey_id', 0)
        ));
    }

    public function insights(): Response
    {
        return $this->success(AiAnalysisService::insights($this->teamId()));
    }

    public function recordEvent(): Response
    {
        return $this->success(
            AiAnalysisService::recordEvent($this->teamId(), $this->request->param()),
            '行为事件已记录',
            201
        );
    }
}
