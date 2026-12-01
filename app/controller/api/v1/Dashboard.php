<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\DashboardService;
use think\Response;

class Dashboard extends ApiController
{
    public function overview(): Response
    {
        return $this->success(DashboardService::overview($this->teamId()));
    }

    public function board(): Response
    {
        $days = (int) $this->request->param('days', 14);
        return $this->success(DashboardService::board($this->teamId(), $days));
    }
}
