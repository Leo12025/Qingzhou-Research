<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\AuthService;
use think\Response;

class Auth extends ApiController
{
    public function register(): Response
    {
        return $this->success(AuthService::register($this->request->param()), '注册成功', 201);
    }

    public function login(): Response
    {
        return $this->success(AuthService::login($this->request->param()), '登录成功');
    }

    public function me(): Response
    {
        return $this->success(AuthService::profile($this->userId(), $this->teamId()));
    }
}
