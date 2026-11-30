<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use think\Response;

class Ping extends ApiController
{
    public function index(): Response
    {
        return $this->success(['pong' => true]);
    }
}
