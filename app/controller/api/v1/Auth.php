<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\AuthService;
use app\service\PlatformSettingsService;
use app\service\RegistrationTokenService;
use think\Response;

class Auth extends ApiController
{
    public function registrationConfig(): Response
    {
        $mode = PlatformSettingsService::registrationMode();
        $data = ['mode' => $mode];
        $token = trim((string) $this->request->param('registration_token', ''));
        if ($token !== '' && in_array($mode, ['invite', 'link'], true)) {
            $team = RegistrationTokenService::preview($token, $mode);
            if ($team !== null) {
                $data['team'] = $team;
            }
        }

        return $this->success($data);
    }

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
