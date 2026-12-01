<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\PlatformSettingsService;
use app\service\TenantService;
use think\Response;

class Tenant extends ApiController
{
    public function index(): Response
    {
        return $this->success(TenantService::overview($this->userId()));
    }

    public function saveSettings(): Response
    {
        return $this->success(PlatformSettingsService::save(
            $this->userId(),
            $this->request->param()
        ));
    }

    public function users(): Response
    {
        return $this->success(TenantService::users($this->userId()));
    }

    public function saveUser(int $id = 0): Response
    {
        $payload = $this->request->param();
        if ($id > 0) {
            $payload['id'] = $id;
        }

        return $this->success(TenantService::saveUser($this->userId(), $payload));
    }

    public function teams(): Response
    {
        return $this->success(TenantService::teams($this->userId()));
    }

    public function createTeam(): Response
    {
        return $this->success(TenantService::createTeam($this->userId(), $this->request->param()));
    }

    public function updateTeam(int $id): Response
    {
        return $this->success(TenantService::updateTeam($this->userId(), $id, $this->request->param()));
    }

    public function mergeTeams(): Response
    {
        return $this->success(TenantService::mergeTeams($this->userId(), $this->request->param()));
    }

    public function splitTeam(): Response
    {
        return $this->success(TenantService::splitTeam($this->userId(), $this->request->param()));
    }

    public function addMember(): Response
    {
        return $this->success(TenantService::addMember($this->userId(), $this->request->param()));
    }

    public function updateMember(int $id): Response
    {
        return $this->success(TenantService::updateMember($this->userId(), $id, $this->request->param()));
    }

    public function deleteMember(int $id): Response
    {
        return $this->success(TenantService::removeMember($this->userId(), $id));
    }
}
