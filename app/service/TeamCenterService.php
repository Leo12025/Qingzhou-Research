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
            'users' => self::users($teamId),
        ];
    }

    public static function users(int $teamId): array
    {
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
        $existing = $id > 0 ? Db::table('users')->where('id', $id)->find() : null;
        $membership = $id > 0
            ? Db::table('team_members')->where('team_id', $teamId)->where('user_id', $id)->find()
            : null;
        if ($id > 0 && ($existing === null || $membership === null)) {
            throw ApiException::validation('用户不属于当前团队');
        }
        if ($id > 0 && AccessService::isPlatformAdmin($id) && !AccessService::isPlatformAdmin($actorId)) {
            throw ApiException::authForbidden();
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
        $role = (string) ($payload['role'] ?? ($membership['role'] ?? 'viewer'));
        $status = array_key_exists('status', $payload) ? (int) $payload['status'] : (int) ($existing['status'] ?? 1);
        self::assertRole($role);
        if (!in_array($status, [0, 1], true)) {
            throw ApiException::validation('用户状态无效', ['status' => ['只能是启用或禁用']]);
        }
        if ($username === '' || mb_strlen($username) > 64) {
            throw ApiException::validation('用户名无效', ['username' => ['请输入 1-64 个字符']]);
        }
        self::assertUnique('users', 'username', $username, $id);
        if ($email !== '') {
            self::assertUnique('users', 'email', $email, $id);
        }
        if ($phone !== '') {
            self::assertUnique('users', 'phone', $phone, $id);
        }
        if ($status === 0 && $id === $actorId) {
            throw ApiException::validation('不能禁用当前账号');
        }

        Db::startTrans();
        try {
            if ($id > 0) {
                AccessService::assertNotLastOwner($teamId, (int) $membership['id'], $role);
                $data = [
                    'username' => $username,
                    'real_name' => $realName !== '' ? $realName : null,
                    'email' => $email !== '' ? $email : null,
                    'phone' => $phone !== '' ? $phone : null,
                    'status' => $status,
                    'updated_at' => date('Y-m-d H:i:s'),
                ];
                if ($password !== '') {
                    if (strlen($password) < 6) {
                        throw ApiException::validation('密码长度不足', ['password' => ['至少 6 位']]);
                    }
                    $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                }
                Db::table('users')->where('id', $id)->update($data);
                Db::table('team_members')->where('id', (int) $membership['id'])->update(['role' => $role]);
                $membershipId = (int) $membership['id'];
            } else {
                if (strlen($password) < 6) {
                    throw ApiException::validation('密码长度不足', ['password' => ['至少 6 位']]);
                }
                $now = date('Y-m-d H:i:s');
                $id = (int) Db::table('users')->insertGetId([
                    'username' => $username,
                    'real_name' => $realName !== '' ? $realName : null,
                    'email' => $email !== '' ? $email : null,
                    'phone' => $phone !== '' ? $phone : null,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'status' => $status,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $membershipId = (int) Db::table('team_members')->insertGetId([
                    'team_id' => $teamId,
                    'user_id' => $id,
                    'role' => $role,
                    'created_at' => $now,
                ]);
            }
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        self::audit($actorId, $teamId, 'team_user_saved', ['user_id' => $id, 'membership_id' => $membershipId]);

        return ['id' => $id, 'membership_id' => $membershipId];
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
