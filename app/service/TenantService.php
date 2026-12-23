<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

final class TenantService
{
    private const ROLES = ['viewer', 'analyst', 'editor', 'owner'];

    private const SURVEY_TEAM_TABLES = [
        'approval_records', 'wecom_messages', 'exam_papers', 'consent_records',
        'exam_events', 'export_jobs', 'query_records', 'analysis_reports',
        'ai_tasks', 'user_events',
    ];

    private const DIRECT_TEAM_TABLES = [
        'registration_tokens', 'webhook_endpoints', 'ai_providers', 'ai_prompt_templates',
        'user_profiles', 'user_identities', 'org_departments', 'segments',
        'notifications', 'wecom_configs', 'api_tokens', 'download_tokens',
    ];

    private const MEMBER_TEAM_TABLES = [
        'user_profiles' => 'login_user_id',
        'notifications' => 'user_id',
        'consent_records' => 'user_id',
        'export_jobs' => 'user_id',
        'user_identities' => 'user_id',
        'approval_records' => 'applicant_id',
        'wecom_messages' => 'user_id',
    ];

    private const TEAM_UNIQUE_COLUMNS = [
        'ai_tasks' => 'idempotency_key',
        'user_events' => 'event_id',
        'user_profiles' => 'external_id',
        'wecom_configs' => 'corp_id',
    ];

    public static function overview(int $userId): array
    {
        AccessService::assertPlatformAdmin($userId);

        return [
            'can_manage' => true,
            'settings' => PlatformSettingsService::all(),
            'users' => self::users($userId),
            'teams' => self::teams($userId),
            'members' => self::members(),
        ];
    }

    public static function users(int $actorId): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $rows = Db::table('users')
            ->field('id,username,real_name,email,phone,status,is_platform_admin,last_login_at')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            $data = is_array($row) ? $row : $row->toArray();
            $data['status'] = (int) ($data['status'] ?? 0);
            $data['is_platform_admin'] = (int) ($data['is_platform_admin'] ?? 0) === 1;
            $names = Db::table('team_members')
                ->join('teams', 'teams.id=team_members.team_id')
                ->where('team_members.user_id', (int) $data['id'])
                ->order('team_members.id', 'asc')
                ->column('teams.name');
            $data['teams'] = array_map(static function ($name): string {
                return (string) $name;
            }, $names);
            $data['team_count'] = count($data['teams']);

            return $data;
        }, $rows);
    }

    public static function teams(int $actorId): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $rows = Db::table('teams')
            ->join('users', 'users.id=teams.owner_id', 'left')
            ->field('teams.id,teams.name,teams.owner_id,teams.advanced_enabled,teams.wecom_enabled,teams.advanced_expires_at,users.username AS owner_name')
            ->order('teams.id', 'asc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            $data = is_array($row) ? $row : $row->toArray();
            $status = AdvancedService::status((int) $data['id']);
            $data['advanced_enabled'] = $status['effective'];
            $data['wecom_enabled'] = $status['effective'];
            $data['advanced_expired'] = $status['expired'];
            $data['advanced_expires_at'] = $status['expires_at'];
            $data['member_count'] = (int) Db::table('team_members')
                ->where('team_id', (int) $data['id'])
                ->count();

            return $data;
        }, $rows);
    }

    public static function members(): array
    {
        $rows = Db::table('team_members')
            ->join('users', 'users.id=team_members.user_id')
            ->join('teams', 'teams.id=team_members.team_id')
            ->field('team_members.id,team_members.team_id,teams.name AS team_name,team_members.user_id,users.username,users.real_name,team_members.role,users.status')
            ->order('team_members.id', 'asc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            $data = is_array($row) ? $row : $row->toArray();
            $data['status'] = (int) ($data['status'] ?? 0);

            return $data;
        }, $rows);
    }

    public static function saveUser(int $actorId, array $payload): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $id = (int) ($payload['id'] ?? 0);
        $existing = $id > 0 ? Db::table('users')->where('id', $id)->find() : null;
        if ($id > 0 && $existing === null) {
            throw ApiException::validation('用户不存在');
        }
        $username = trim((string) ($payload['username'] ?? ($existing['username'] ?? '')));
        $realName = array_key_exists('real_name', $payload)
            ? trim((string) $payload['real_name'])
            : (string) ($existing['real_name'] ?? '');
        $email = array_key_exists('email', $payload)
            ? trim((string) $payload['email'])
            : (string) ($existing['email'] ?? '');
        $phone = array_key_exists('phone', $payload)
            ? trim((string) $payload['phone'])
            : (string) ($existing['phone'] ?? '');
        $password = (string) ($payload['password'] ?? '');
        $status = array_key_exists('status', $payload) ? (int) $payload['status'] : (int) ($existing['status'] ?? 1);
        if (!in_array($status, [0, 1], true)) {
            throw ApiException::validation('用户状态无效', ['status' => ['只能是启用或禁用']]);
        }
        if ($username === '' || mb_strlen($username) > 64) {
            throw ApiException::validation('用户名无效', ['username' => ['请输入 1-64 个字符']]);
        }
        if (($existing === null || $password !== '') && strlen($password) < 6) {
            throw ApiException::validation('密码长度不足', ['password' => ['至少 6 位']]);
        }
        if ($status === 0 && $id === $actorId) {
            throw ApiException::validation('不能禁用当前账号');
        }
        if ($status === 0 && $id > 0 && AccessService::isPlatformAdmin($id)
            && AccessService::activePlatformAdminCount() <= 1) {
            throw ApiException::validation('至少需要保留一名启用的平台管理员');
        }
        self::assertUnique('users', 'username', $username, $id);
        if ($email !== '') {
            self::assertUnique('users', 'email', $email, $id);
        }
        if ($phone !== '') {
            self::assertUnique('users', 'phone', $phone, $id);
        }

        $teamId = (int) ($payload['team_id'] ?? 0);
        $role = (string) ($payload['role'] ?? 'viewer');
        if ($teamId > 0) {
            self::assertTeamExists($teamId);
            self::assertRole($role);
        }

        Db::startTrans();
        try {
            $data = [
                'username' => $username,
                'real_name' => $realName !== '' ? $realName : null,
                'email' => $email !== '' ? $email : null,
                'phone' => $phone !== '' ? $phone : null,
                'status' => $status,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($password !== '') {
                $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            }
            if ($id > 0) {
                Db::table('users')->where('id', $id)->update($data);
            } else {
                $now = date('Y-m-d H:i:s');
                $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                $data['created_at'] = $now;
                $id = (int) Db::table('users')->insertGetId($data);
            }
            $membershipId = 0;
            if ($id > 0 && $teamId > 0) {
                $exists = Db::table('team_members')->where('team_id', $teamId)->where('user_id', $id)->find();
                if ($exists !== null) {
                    throw ApiException::of('CONFLICT', '用户已在指定团队中', 409);
                }
                $membershipId = (int) Db::table('team_members')->insertGetId([
                    'team_id' => $teamId,
                    'user_id' => $id,
                    'role' => $role,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, 'tenant_user_saved', ['user_id' => $id, 'membership_id' => $membershipId, 'team_id' => $teamId]);

        return ['id' => $id, 'membership_id' => $membershipId];
    }

    public static function createTeam(int $actorId, array $payload): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 128) {
            throw ApiException::validation('团队名称无效', ['name' => ['请输入 1-128 个字符']]);
        }
        $ownerId = (int) ($payload['owner_id'] ?? 0);
        if ($ownerId <= 0) {
            $ownerId = $actorId;
        }
        $owner = Db::table('users')->where('id', $ownerId)->where('status', 1)->find();
        if ($owner === null) {
            throw ApiException::validation('团队所有者不存在', ['owner_id' => ['请选择已启用的用户']]);
        }

        // 企微投放已归纳为高级能力，由高级开关统一驱动。
        $advancedEnabled = (self::boolOption($payload, 'advanced_enabled', false)
            || self::boolOption($payload, 'wecom_enabled', false)) ? 1 : 0;
        $expiresAt = $advancedEnabled === 1
            ? self::normalizeAdvancedExpiresAt($payload['advanced_expires_at'] ?? null)
            : null;
        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            $teamId = (int) Db::table('teams')->insertGetId([
                'name' => $name,
                'owner_id' => $ownerId,
                'advanced_enabled' => $advancedEnabled,
                'wecom_enabled' => $advancedEnabled,
                'advanced_expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Db::table('team_members')->insert([
                'team_id' => $teamId,
                'user_id' => $ownerId,
                'role' => 'owner',
                'created_at' => $now,
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, 'tenant_team_created', [
            'team_id' => $teamId,
            'owner_id' => $ownerId,
            'advanced_enabled' => (bool) $advancedEnabled,
            'advanced_expires_at' => $expiresAt,
        ]);

        $status = AdvancedService::status($teamId);

        return [
            'id' => $teamId,
            'name' => $name,
            'advanced_enabled' => $status['effective'],
            'wecom_enabled' => $status['effective'],
            'advanced_expired' => $status['expired'],
            'advanced_expires_at' => $status['expires_at'],
        ];
    }

    public static function updateTeam(int $actorId, int $teamId, array $payload): array
    {
        AccessService::assertPlatformAdmin($actorId);
        self::assertTeamExists($teamId);

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 128) {
            throw ApiException::validation('团队名称无效', ['name' => ['请输入 1-128 个字符']]);
        }
        $updates = [
            'name' => $name,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $detail = ['team_id' => $teamId, 'name' => $name];
        if (array_key_exists('advanced_enabled', $payload) || array_key_exists('wecom_enabled', $payload)) {
            $advancedEnabled = array_key_exists('advanced_enabled', $payload)
                ? (self::boolOption($payload, 'advanced_enabled', false) ? 1 : 0)
                : (self::boolOption($payload, 'wecom_enabled', false) ? 1 : 0);
            $updates['advanced_enabled'] = $advancedEnabled;
            $updates['wecom_enabled'] = $advancedEnabled;
            $detail['advanced_enabled'] = (bool) $advancedEnabled;
            $detail['wecom_enabled'] = (bool) $advancedEnabled;
        }
        if (array_key_exists('advanced_expires_at', $payload)) {
            $expiresAt = self::normalizeAdvancedExpiresAt($payload['advanced_expires_at']);
            $updates['advanced_expires_at'] = $expiresAt;
            $detail['advanced_expires_at'] = $expiresAt;
        }
        if (isset($updates['advanced_enabled']) && $updates['advanced_enabled'] === 0) {
            $updates['advanced_expires_at'] = null;
            $detail['advanced_expires_at'] = null;
        }
        Db::table('teams')->where('id', $teamId)->update($updates);
        self::audit($actorId, 'tenant_team_updated', $detail);

        $status = AdvancedService::status($teamId);

        return [
            'id' => $teamId,
            'name' => $name,
            'advanced_enabled' => $status['effective'],
            'wecom_enabled' => $status['effective'],
            'advanced_expired' => $status['expired'],
            'advanced_expires_at' => $status['expires_at'],
        ];
    }

    public static function addMember(int $actorId, array $payload): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $teamId = (int) ($payload['team_id'] ?? 0);
        self::assertTeamExists($teamId);
        $userId = (int) ($payload['user_id'] ?? 0);
        $username = trim((string) ($payload['username'] ?? ''));
        if ($userId > 0) {
            $user = Db::table('users')->where('id', $userId)->find();
        } elseif ($username !== '') {
            $user = Db::table('users')->where('username', $username)->find();
        } else {
            throw ApiException::validation('请选择要添加的用户');
        }
        if ($user === null) {
            throw ApiException::validation('用户不存在');
        }
        $userId = (int) $user['id'];
        $role = (string) ($payload['role'] ?? 'viewer');
        self::assertRole($role);
        $exists = Db::table('team_members')->where('team_id', $teamId)->where('user_id', $userId)->find();
        if ($exists !== null) {
            throw ApiException::of('CONFLICT', '用户已在当前团队中', 409);
        }
        $membershipId = (int) Db::table('team_members')->insertGetId([
            'team_id' => $teamId,
            'user_id' => $userId,
            'role' => $role,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        self::audit($actorId, 'tenant_member_added', ['team_id' => $teamId, 'user_id' => $userId, 'membership_id' => $membershipId]);

        return ['id' => $membershipId, 'user_id' => $userId];
    }

    public static function updateMember(int $actorId, int $membershipId, array $payload): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $membership = Db::table('team_members')->where('id', $membershipId)->find();
        if ($membership === null) {
            throw ApiException::validation('团队成员不存在');
        }
        $teamId = (int) $membership['team_id'];
        $role = (string) ($payload['role'] ?? $membership['role']);
        self::assertRole($role);
        AccessService::assertNotLastOwner($teamId, $membershipId, $role);

        Db::startTrans();
        try {
            Db::table('team_members')->where('id', $membershipId)->update(['role' => $role]);
            if (array_key_exists('status', $payload)) {
                $status = (int) $payload['status'];
                if (!in_array($status, [0, 1], true)) {
                    throw ApiException::validation('用户状态无效');
                }
                if ($status === 0 && (int) $membership['user_id'] === $actorId) {
                    throw ApiException::validation('不能禁用当前账号');
                }
                Db::table('users')->where('id', (int) $membership['user_id'])->update([
                    'status' => $status,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, 'tenant_member_updated', ['team_id' => $teamId, 'membership_id' => $membershipId, 'role' => $role]);

        return ['id' => $membershipId, 'role' => $role];
    }

    public static function removeMember(int $actorId, int $membershipId): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $membership = Db::table('team_members')->where('id', $membershipId)->find();
        if ($membership === null) {
            throw ApiException::validation('团队成员不存在');
        }
        if ((int) $membership['user_id'] === $actorId) {
            throw ApiException::validation('不能移除当前账号');
        }
        $teamId = (int) $membership['team_id'];
        AccessService::assertNotLastOwner($teamId, $membershipId, 'viewer');
        Db::table('team_members')->where('id', $membershipId)->delete();
        self::audit($actorId, 'tenant_member_removed', ['team_id' => $teamId, 'membership_id' => $membershipId]);

        return ['id' => $membershipId];
    }

    public static function mergeTeams(int $actorId, array $payload): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $sourceId = (int) ($payload['source_team_id'] ?? 0);
        $targetId = (int) ($payload['target_team_id'] ?? 0);
        self::assertTeamExists($sourceId);
        self::assertTeamExists($targetId);
        if ($sourceId === $targetId) {
            throw ApiException::validation('源团队与目标团队不能相同', ['target_team_id' => ['请选择其他团队']]);
        }

        $includeData = self::boolOption($payload, 'include_data', false);
        $keepSource = self::boolOption($payload, 'keep_source', true);
        $dataStats = [
            'surveys' => 0,
            'survey_team_rows' => 0,
            'attachments' => 0,
            'direct_rows' => 0,
            'skipped' => 0,
        ];

        $sourceMembers = Db::table('team_members')
            ->where('team_id', $sourceId)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $moved = 0;
        $merged = 0;

        Db::startTrans();
        try {
            if ($includeData) {
                $surveyIds = Db::table('surveys')->where('team_id', $sourceId)->column('id');
                $dataStats = self::moveSurveyData($sourceId, $targetId, $surveyIds);
                $direct = self::moveDirectTeamData($sourceId, $targetId);
                $dataStats['direct_rows'] = $direct['moved'];
                $dataStats['skipped'] += $direct['skipped'];
            }

            foreach ($sourceMembers as $row) {
                $data = is_array($row) ? $row : $row->toArray();
                $membershipId = (int) $data['id'];
                $userId = (int) $data['user_id'];
                $role = (string) $data['role'];
                $existing = Db::table('team_members')
                    ->where('team_id', $targetId)
                    ->where('user_id', $userId)
                    ->find();
                if ($existing !== null) {
                    $currentRank = AccessService::ROLE_RANK[(string) $existing['role']] ?? 0;
                    $incomingRank = AccessService::ROLE_RANK[$role] ?? 0;
                    if ($incomingRank > $currentRank) {
                        Db::table('team_members')->where('id', (int) $existing['id'])->update(['role' => $role]);
                    }
                    Db::table('team_members')->where('id', $membershipId)->delete();
                    $merged++;
                } else {
                    Db::table('team_members')->where('id', $membershipId)->update(['team_id' => $targetId]);
                    $moved++;
                }
            }

            $owners = Db::table('team_members')
                ->where('team_id', $targetId)
                ->where('role', 'owner')
                ->order('id', 'asc')
                ->select()
                ->toArray();
            if ($owners === []) {
                throw ApiException::of('CONFLICT', '目标团队至少需要保留一名所有者', 409);
            }
            $targetOwnerId = (int) (((is_array($owners[0]) ? $owners[0] : $owners[0]->toArray())['user_id']) ?? 0);
            Db::table('teams')->where('id', $targetId)->update([
                'owner_id' => $targetOwnerId,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            if ($keepSource) {
                Db::table('teams')->where('id', $sourceId)->update([
                    'owner_id' => 0,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } else {
                self::deleteTeamIfEmpty($sourceId);
            }
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, 'tenant_team_merged', [
            'source_team_id' => $sourceId,
            'target_team_id' => $targetId,
            'moved' => $moved,
            'merged' => $merged,
            'include_data' => $includeData,
            'keep_source' => $keepSource,
            'data' => $dataStats,
        ]);

        return [
            'source_team_id' => $sourceId,
            'target_team_id' => $targetId,
            'moved' => $moved,
            'merged' => $merged,
            'include_data' => $includeData,
            'keep_source' => $keepSource,
            'data' => $dataStats,
        ];
    }

    public static function splitTeam(int $actorId, array $payload): array
    {
        AccessService::assertPlatformAdmin($actorId);

        $sourceId = (int) ($payload['source_team_id'] ?? 0);
        self::assertTeamExists($sourceId);
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 128) {
            throw ApiException::validation('团队名称无效', ['name' => ['请输入 1-128 个字符']]);
        }
        $rawMemberIds = $payload['member_ids'] ?? $payload['user_ids'] ?? [];
        if (!is_array($rawMemberIds)) {
            $rawMemberIds = explode(',', (string) $rawMemberIds);
        }
        $memberIds = array_values(array_unique(array_filter(array_map(static function ($value): int {
            return (int) $value;
        }, $rawMemberIds))));
        if ($memberIds === []) {
            throw ApiException::validation('请选择要分离的团队成员', ['member_ids' => ['至少选择一名成员']]);
        }

        $members = Db::table('team_members')
            ->where('team_id', $sourceId)
            ->whereIn('id', $memberIds)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        if (count($members) !== count($memberIds)) {
            throw ApiException::validation('成员不属于源团队', ['member_ids' => ['请重新选择成员']]);
        }
        $ownerId = (int) ($payload['owner_id'] ?? 0);
        $selectedUserIds = array_map(static function ($row): int {
            $data = is_array($row) ? $row : $row->toArray();

            return (int) $data['user_id'];
        }, $members);
        if ($ownerId <= 0 || !in_array($ownerId, $selectedUserIds, true)) {
            throw ApiException::validation('新团队所有者无效', ['owner_id' => ['请选择已选成员']]);
        }
        $owner = Db::table('users')->where('id', $ownerId)->where('status', 1)->find();
        if ($owner === null) {
            throw ApiException::validation('新团队所有者不存在', ['owner_id' => ['请选择已启用的用户']]);
        }
        $carryMemberData = self::boolOption($payload, 'carry_member_data', false);

        $selectedMap = array_flip($memberIds);
        $allMembers = Db::table('team_members')->where('team_id', $sourceId)->select()->toArray();
        $remainingCount = 0;
        $remainingOwners = 0;
        foreach ($allMembers as $row) {
            $data = is_array($row) ? $row : $row->toArray();
            if (isset($selectedMap[(int) $data['id']])) {
                continue;
            }
            $remainingCount++;
            if ((string) $data['role'] === 'owner') {
                $remainingOwners++;
            }
        }
        if ($remainingOwners === 0) {
            throw ApiException::of('CONFLICT', '源团队至少需要保留一名所有者', 409);
        }

        $now = date('Y-m-d H:i:s');
        $dataStats = ['member_rows' => 0, 'surveys' => 0, 'survey_team_rows' => 0, 'attachments' => 0, 'skipped' => 0];
        Db::startTrans();
        try {
            $newTeamId = (int) Db::table('teams')->insertGetId([
                'name' => $name,
                'owner_id' => $ownerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ($members as $row) {
                $data = is_array($row) ? $row : $row->toArray();
                $role = (int) $data['user_id'] === $ownerId ? 'owner' : (string) $data['role'];
                Db::table('team_members')->where('id', (int) $data['id'])->update([
                    'team_id' => $newTeamId,
                    'role' => $role,
                ]);
            }
            if ($carryMemberData) {
                $dataStats = self::moveMemberData($sourceId, $newTeamId, $selectedUserIds);
            }
            if ($remainingCount === 0) {
                Db::table('teams')->where('id', $sourceId)->update([
                    'owner_id' => 0,
                    'updated_at' => $now,
                ]);
            }
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, 'tenant_team_split', [
            'source_team_id' => $sourceId,
            'new_team_id' => $newTeamId,
            'member_ids' => $memberIds,
            'owner_id' => $ownerId,
            'carry_member_data' => $carryMemberData,
            'data' => $dataStats,
        ]);

        return [
            'source_team_id' => $sourceId,
            'team_id' => $newTeamId,
            'name' => $name,
            'moved' => count($memberIds),
            'carry_member_data' => $carryMemberData,
            'data' => $dataStats,
        ];
    }

    private static function boolOption(array $payload, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $payload)) {
            return $default;
        }
        $value = $payload[$key];
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function normalizeAdvancedExpiresAt(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && in_array(trim(strtolower($value)), ['', 'never', 'null'], true))) {
            return null;
        }
        $text = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            $text .= ' 23:59:59';
        }
        $timestamp = strtotime($text);
        if ($timestamp === false) {
            throw ApiException::validation('高级功能到期时间无效', ['advanced_expires_at' => ['请输入有效的日期时间']]);
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    private static function moveSurveyData(int $sourceId, int $targetId, array $surveyIds): array
    {
        $stats = ['surveys' => 0, 'survey_team_rows' => 0, 'attachments' => 0, 'skipped' => 0];
        $surveyIds = array_values(array_unique(array_filter(array_map(static function ($value): int {
            return (int) $value;
        }, $surveyIds))));
        if ($surveyIds === []) {
            return $stats;
        }

        $stats['surveys'] = (int) Db::table('surveys')
            ->where('team_id', $sourceId)
            ->whereIn('id', $surveyIds)
            ->update(['team_id' => $targetId]);

        foreach (self::SURVEY_TEAM_TABLES as $table) {
            $rows = Db::table($table)
                ->where('team_id', $sourceId)
                ->whereIn('survey_id', $surveyIds)
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $data = is_array($row) ? $row : $row->toArray();
                if (self::hasTeamConflict($table, $targetId, $data, [self::TEAM_UNIQUE_COLUMNS[$table] ?? ''])) {
                    $stats['skipped']++;
                    continue;
                }
                Db::table($table)->where('id', (int) $data['id'])->update(['team_id' => $targetId]);
                $stats['survey_team_rows']++;
            }
        }
        $stats['attachments'] = self::moveAttachments($sourceId, $targetId);

        return $stats;
    }

    private static function moveDirectTeamData(int $sourceId, int $targetId): array
    {
        $stats = ['moved' => 0, 'skipped' => 0];
        foreach (self::DIRECT_TEAM_TABLES as $table) {
            $rows = Db::table($table)->where('team_id', $sourceId)->select()->toArray();
            foreach ($rows as $row) {
                $data = is_array($row) ? $row : $row->toArray();
                if (self::hasTeamConflict($table, $targetId, $data, [self::TEAM_UNIQUE_COLUMNS[$table] ?? ''])) {
                    $stats['skipped']++;
                    continue;
                }
                Db::table($table)->where('id', (int) $data['id'])->update(['team_id' => $targetId]);
                $stats['moved']++;
            }
        }

        return $stats;
    }

    private static function moveMemberData(int $sourceId, int $targetId, array $userIds): array
    {
        $stats = ['member_rows' => 0, 'surveys' => 0, 'survey_team_rows' => 0, 'attachments' => 0, 'skipped' => 0];
        $userIds = array_values(array_unique(array_filter(array_map(static function ($value): int {
            return (int) $value;
        }, $userIds))));
        if ($userIds === []) {
            return $stats;
        }

        foreach (self::MEMBER_TEAM_TABLES as $table => $userColumn) {
            $rows = Db::table($table)
                ->where('team_id', $sourceId)
                ->whereIn($userColumn, $userIds)
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $data = is_array($row) ? $row : $row->toArray();
                if (self::hasTeamConflict($table, $targetId, $data, [self::TEAM_UNIQUE_COLUMNS[$table] ?? ''])) {
                    $stats['skipped']++;
                    continue;
                }
                Db::table($table)->where('id', (int) $data['id'])->update(['team_id' => $targetId]);
                $stats['member_rows']++;
            }
        }

        $surveyIds = Db::table('surveys')
            ->where('team_id', $sourceId)
            ->whereIn('creator_id', $userIds)
            ->column('id');
        if ($surveyIds !== []) {
            $surveyStats = self::moveSurveyData($sourceId, $targetId, $surveyIds);
            $stats['surveys'] = $surveyStats['surveys'];
            $stats['survey_team_rows'] = $surveyStats['survey_team_rows'];
            $stats['attachments'] = $surveyStats['attachments'];
            $stats['skipped'] += $surveyStats['skipped'];
        }

        return $stats;
    }

    private static function moveAttachments(int $sourceId, int $targetId): int
    {
        $prefix = 'team/' . $sourceId . '/';
        $targetPrefix = 'team/' . $targetId . '/';
        $rows = Db::table('attachments')->whereLike('path', $prefix . '%')->select()->toArray();
        $base = public_path() . 'uploads' . DIRECTORY_SEPARATOR;
        foreach ($rows as $row) {
            $data = is_array($row) ? $row : $row->toArray();
            $path = (string) $data['path'];
            $newPath = $targetPrefix . substr($path, strlen($prefix));
            $oldFile = $base . str_replace('/', DIRECTORY_SEPARATOR, $path);
            $newFile = $base . str_replace('/', DIRECTORY_SEPARATOR, $newPath);
            if (is_file($oldFile)) {
                $dir = dirname($newFile);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                if (!is_file($newFile)) {
                    @copy($oldFile, $newFile);
                }
            }
            $update = ['path' => $newPath];
            if ((string) $data['owner_type'] === 'team') {
                $update['owner_id'] = $targetId;
            }
            Db::table('attachments')->where('id', (int) $data['id'])->update($update);
        }

        return count($rows);
    }

    private static function hasTeamConflict(string $table, int $teamId, array $data, array $columns): bool
    {
        foreach ($columns as $column) {
            if ($column === '' || !array_key_exists($column, $data) || $data[$column] === null || $data[$column] === '') {
                continue;
            }
            $query = Db::table($table)->where('team_id', $teamId)->where($column, $data[$column]);
            if (!empty($data['id'])) {
                $query->where('id', '<>', (int) $data['id']);
            }
            if ($query->find() !== null) {
                return true;
            }
        }

        return false;
    }

    private static function deleteTeamIfEmpty(int $teamId): void
    {
        $remaining = self::residualTeamData($teamId);
        if ($remaining !== []) {
            $parts = [];
            foreach ($remaining as $table => $count) {
                $parts[] = $table . '(' . $count . ')';
            }
            throw ApiException::of('CONFLICT', '源团队仍有未迁移数据，无法删除：' . implode('、', $parts), 409);
        }
        Db::table('teams')->where('id', $teamId)->delete();
    }

    private static function residualTeamData(int $teamId): array
    {
        $tables = array_values(array_unique(array_merge(
            ['surveys', 'team_members'],
            self::SURVEY_TEAM_TABLES,
            self::DIRECT_TEAM_TABLES,
            array_keys(self::MEMBER_TEAM_TABLES)
        )));
        $remaining = [];
        foreach ($tables as $table) {
            $count = (int) Db::table($table)->where('team_id', $teamId)->count();
            if ($count > 0) {
                $remaining[$table] = $count;
            }
        }
        $attachments = (int) Db::table('attachments')->whereLike('path', 'team/' . $teamId . '/%')->count();
        if ($attachments > 0) {
            $remaining['attachments'] = $attachments;
        }

        return $remaining;
    }

    private static function assertRole(string $role): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw ApiException::validation('成员角色无效', ['role' => ['可选值：viewer/analyst/editor/owner']]);
        }
    }

    private static function assertTeamExists(int $teamId): void
    {
        if ($teamId <= 0 || Db::table('teams')->where('id', $teamId)->find() === null) {
            throw ApiException::validation('团队不存在', ['team_id' => ['请选择有效团队']]);
        }
    }

    private static function assertUnique(string $table, string $field, string $value, int $excludeId): void
    {
        $query = Db::table($table)->where($field, $value);
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        if ($query->find() !== null) {
            throw ApiException::validation('字段值已存在', [$field => ['已被其他用户使用']]);
        }
    }

    private static function audit(int $userId, string $action, array $detail): void
    {
        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => null,
            'action' => $action,
            'target' => 'platform',
            'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
