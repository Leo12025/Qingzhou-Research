<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\PlatformSettingsService;
use app\service\RegistrationTokenService;
use app\service\TeamCenterService;
use think\Response;

class TeamCenter extends ApiController
{
    public function index(): Response
    {
        return $this->success(TeamCenterService::overview($this->userId(), $this->teamId()));
    }

    public function settings(): Response
    {
        return $this->success(PlatformSettingsService::teamAll($this->teamId()));
    }

    public function saveSettings(): Response
    {
        return $this->success(PlatformSettingsService::teamSave(
            $this->teamId(),
            $this->userId(),
            $this->request->param()
        ));
    }

    public function updateTeam(): Response
    {
        return $this->success(TeamCenterService::updateTeam(
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function users(): Response
    {
        return $this->success(TeamCenterService::users($this->teamId()));
    }

    public function members(): Response
    {
        return $this->success(TeamCenterService::members($this->teamId()));
    }

    public function saveUser(int $id = 0): Response
    {
        $payload = $this->request->param();
        if ($id > 0) {
            $payload['id'] = $id;
        }

        return $this->success(TeamCenterService::saveUser(
            $this->userId(),
            $this->teamId(),
            $payload
        ));
    }

    public function addMember(): Response
    {
        return $this->success(TeamCenterService::addMember(
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function updateMember(int $id): Response
    {
        return $this->success(TeamCenterService::updateMember(
            $this->userId(),
            $this->teamId(),
            $id,
            $this->request->param()
        ));
    }

    public function deleteMember(int $id): Response
    {
        return $this->success(TeamCenterService::removeMember($this->userId(), $this->teamId(), $id));
    }

    public function registrationTokens(): Response
    {
        return $this->success(RegistrationTokenService::index($this->userId(), $this->teamId()));
    }

    public function createRegistrationToken(): Response
    {
        return $this->success(RegistrationTokenService::create(
            $this->userId(),
            $this->teamId(),
            $this->request->param()
        ));
    }

    public function disableRegistrationToken(int $id): Response
    {
        return $this->success(RegistrationTokenService::disable($this->userId(), $this->teamId(), $id));
    }
}
