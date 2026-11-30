<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\TemplateService;
use think\Response;

class Template extends ApiController
{
    public function index(): Response
    {
        return $this->success(TemplateService::index($this->userId(), $this->request->param()));
    }

    public function createSurvey(string $id): Response
    {
        return $this->success(
            TemplateService::createSurvey($id, $this->userId(), $this->teamId()),
            '创建成功',
            201
        );
    }

    public function saveAsTemplate(int $id): Response
    {
        return $this->success(
            TemplateService::saveAsTemplate($id, $this->userId(), $this->teamId(), $this->request->param()),
            '保存成功',
            201
        );
    }

    public function delete(string $id): Response
    {
        return $this->success(TemplateService::delete($id, $this->userId()));
    }
}
