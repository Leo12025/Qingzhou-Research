<?php

declare(strict_types=1);

namespace app\controller\api\s;

use app\controller\ApiController;
use app\service\QueryService;
use think\Response;

class Query extends ApiController
{
    public function search(string $hash): Response
    {
        return $this->success(QueryService::publicQuery($hash, $this->request->param()));
    }
}
