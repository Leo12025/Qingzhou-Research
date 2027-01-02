<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\SurveyService;
use app\service\SurveyStatsService;
use think\Response;

class Survey extends ApiController
{
    public function index(): Response
    {
        return $this->success(SurveyService::index($this->userId(), $this->teamId(), $this->request->param()));
    }

    public function create(): Response
    {
        $survey = SurveyService::create($this->request->param(), $this->userId(), $this->teamId());

        return $this->success($survey, '创建成功', 201);
    }

    public function read(int $id): Response
    {
        return $this->success(SurveyService::detail($id, $this->userId(), $this->teamId()));
    }

    public function delete(int $id): Response
    {
        return $this->success(SurveyService::softDelete($id, $this->userId(), $this->teamId()));
    }

    public function stats(int $id): Response
    {
        return $this->success(SurveyStatsService::stats(
            $id,
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function responses(int $id): Response
    {
        return $this->success(SurveyStatsService::responses(
            $id,
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function withdrawApproval(int $id): Response
    {
        return $this->success([
            'survey' => SurveyService::withdrawApproval($id, $this->userId(), $this->teamId()),
        ]);
    }

    public function saveDraft(int $id): Response
    {
        return $this->success(SurveyService::saveDraft(
            $id,
            $this->request->param(),
            $this->userId(),
            $this->teamId()
        ));
    }

    public function publish(int $id): Response
    {
        return $this->success(SurveyService::publish($id, $this->userId(), $this->teamId()));
    }

    public function publishPreview(int $id): Response
    {
        return $this->success(SurveyService::publishPreview($id, $this->userId(), $this->teamId()));
    }

    public function requestApproval(int $id): Response
    {
        return $this->success(SurveyService::requestApproval($id, $this->userId(), $this->teamId()));
    }

    public function pause(int $id): Response
    {
        return $this->success(SurveyService::pause($id, $this->userId(), $this->teamId()));
    }

    public function resume(int $id): Response
    {
        return $this->success(SurveyService::resume($id, $this->userId(), $this->teamId()));
    }

    public function close(int $id): Response
    {
        return $this->success(SurveyService::close($id, $this->userId(), $this->teamId()));
    }

    public function duplicate(int $id): Response
    {
        return $this->success(SurveyService::duplicate($id, $this->userId(), $this->teamId()), '复制成功', 201);
    }

    public function versions(int $id): Response
    {
        return $this->success(SurveyService::versions($id, $this->userId(), $this->teamId()));
    }

    public function channels(int $id): Response
    {
        return $this->success(SurveyService::channels($id, $this->userId(), $this->teamId()));
    }

    public function createChannel(int $id): Response
    {
        $channel = SurveyService::createChannel(
            $id,
            $this->request->param(),
            $this->userId(),
            $this->teamId()
        );

        return $this->success($channel, '渠道创建成功', 201);
    }
}
