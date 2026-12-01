<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\QueryService;
use think\Response;

class Query extends ApiController
{
    public function import(int $id): Response
    {
        $attachmentId = (int) $this->request->param('attachment_id', 0);

        return $this->success(QueryService::import(
            $id,
            $this->userId(),
            $this->teamId(),
            $attachmentId
        ));
    }

    public function config(int $id): Response
    {
        return $this->success(QueryService::config($id, $this->userId(), $this->teamId()));
    }

    public function saveConfig(int $id): Response
    {
        return $this->success(QueryService::saveConfig(
            $id,
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }
}
