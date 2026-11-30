<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\ApprovalService;
use think\Response;

class Approval extends ApiController
{
    public function index(): Response
    {
        return $this->success(ApprovalService::index($this->teamId(), $this->request->param()));
    }

    public function approve(int $id): Response
    {
        return $this->success(ApprovalService::approve(
            $id,
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function reject(int $id): Response
    {
        return $this->success(ApprovalService::reject(
            $id,
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }
}
