<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use think\Response;

class Auth extends ApiController
{
    public function me(): Response
    {
        return $this->success([
            'user_id' => $this->userId(),
            'team_id' => $this->teamId(),
        ]);
    }
}
