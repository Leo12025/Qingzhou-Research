<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

final class TeamCenterService
{
    private const ROLES = ['viewer', 'analyst', 'editor', 'owner'];

    public static function overview(int $userId, int $teamId): array
    {
        AccessService::assertManager($userId, $teamId);
        $team = Db::table('teams')->where('id', $teamId)->find();
        if ($team === null) {
            throw ApiException::authForbidden();
        }

        return [
            'can_manage' => true,
            'team' => [
                'id' => (int) $team['id'],
                'name' => (string) $team['name'],
                'role' => AccessService::teamRole($userId, $teamId),
                'advanced_enabled' => AdvancedService::isEnabled($teamId),
                'wecom_enabled' => WecomService::isEnabled($teamId),
            ],
            'users' => self::users($userId, $teamId),
        ];
    }

    public static function users(int $actorId, int $teamId): array
    {
        AccessService::assertManager($actorId, $teamId);

        $rows = Db::table('users')
            ->join('team_members', 'team_members.user_id=users.id')
            ->field('users.id,users.username,users.real_name,users.email,users.phone,users.status,users.last_login_at,team_members.id AS membership_id,team_members.role')
            ->where('team_members.team_id', $teamId)
            ->order('users.id', 'asc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            $data = is_array($row) ? $row : $row->toArray();
            $data['status'] = (int) ($data['status'] ?? 0);

            return $data;
        }, $rows);
    }

    public static function saveUser(int $actorId, int $teamId, array $payload): array
    {
        AccessService::assertManager($actorId, $teamId);

        $id = (int) ($payload['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::of('FORBIDDEN', '团队内不允许新增用户，请使用注册令牌邀请成员', 403);
        }
        $membership = Db::table('team_members')
            ->where('team_id', $teamId)
            ->where('user_id', $id)
            ->find();
        if ($membership === null) {
            throw ApiException::validation('成员不属于当前团队');
        }
        if (AccessService::isPlatformAdmin($id) && !AccessService::isPlatformAdmin($actorId)) {
            throw ApiException::authForbidden();
        }

        $role = (string) ($payload['role'] ?? ($membership['role'] ?? 'viewer'));
        self::assertRole($role);
        $membershipId = (int) $membership['id'];

        Db::startTrans();
        try {
            AccessService::assertNotLastOwner($teamId, $membershipId, $role);
            Db::table('team_members')->where('id', $membershipId)->update(['role' => $role]);
            self::syncOwner($teamId, $id, $role);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, $teamId, 'team_member_saved', ['user_id' => $id, 'membership_id' => $membershipId, 'role' => $role]);

        return ['id' => $id, 'membership_id' => $membershipId, 'role' => $role];
    }

    public static function removeMember(int $actorId, int $teamId, int $membershipId): array
    {
        AccessService::assertManager($actorId, $teamId);

        $membership = Db::table('team_members')
            ->where('id', $membershipId)
            ->where('team_id', $teamId)
            ->find();
        if ($membership === null) {
            throw ApiException::validation('团队成员不存在');
        }
        if ((int) $membership['user_id'] === $actorId) {
            throw ApiException::validation('不能移除当前账号');
        }
        AccessService::assertNotLastOwner($teamId, $membershipId, 'viewer');

        Db::startTrans();
        try {
            Db::table('team_members')->where('id', $membershipId)->delete();
            self::syncOwner($teamId, (int) $membership['user_id'], 'viewer');
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, $teamId, 'team_member_removed', ['membership_id' => $membershipId]);

        return ['id' => $membershipId];
    }

    public static function updateTeam(int $actorId, int $teamId, array $payload): array
    {
        AccessService::assertManager($actorId, $teamId);

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 128) {
            throw ApiException::validation('团队名称无效', ['name' => ['请输入 1-128 个字符']]);
        }
        Db::table('teams')->where('id', $teamId)->update([
            'name' => $name,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::audit($actorId, $teamId, 'team_profile_updated', ['team_id' => $teamId, 'name' => $name]);

        return ['id' => $teamId, 'name' => $name];
    }

    private static function assertRole(string $role): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw ApiException::validation('成员角色无效', ['role' => ['可选值：viewer/analyst/editor/owner']]);
        }
    }

    private static function syncOwner(int $teamId, int $userId, string $role): void
    {
        $team = Db::table('teams')->field('owner_id')->where('id', $teamId)->find();
        if ($team === null) {
            return;
        }
        if ($role === 'owner') {
            Db::table('teams')->where('id', $teamId)->update(['owner_id' => $userId]);
            return;
        }
        if ((int) ($team['owner_id'] ?? 0) !== $userId) {
            return;
        }
        $nextOwner = (int) Db::table('team_members')
            ->where('team_id', $teamId)
            ->where('role', 'owner')
            ->where('user_id', '<>', $userId)
            ->order('id', 'asc')
            ->value('user_id');
        if ($nextOwner > 0) {
            Db::table('teams')->where('id', $teamId)->update(['owner_id' => $nextOwner]);
        }
    }

    private static function audit(int $userId, int $teamId, string $action, array $detail): void
    {
        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => null,
            'action' => $action,
            'target' => 'team:' . $teamId,
            'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
