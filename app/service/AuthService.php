<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

final class AuthService
{
    public static function register(array $payload): array
    {
        $mode = PlatformSettingsService::registrationMode();
        $registrationToken = trim((string) ($payload['registration_token'] ?? ''));
        if ($mode === 'closed' && $registrationToken === '') {
            throw ApiException::of('REGISTRATION_DISABLED', '当前不开放注册，请使用注册令牌加入团队', 403);
        }
        $tokenRow = null;
        $inviteTeamId = 0;
        if ($registrationToken !== '') {
            $tokenRow = RegistrationTokenService::assertUsable($registrationToken);
            $inviteTeamId = (int) ($tokenRow['team_id'] ?? 0);
            if ($inviteTeamId > 0 && Db::table('teams')->where('id', $inviteTeamId)->find() === null) {
                throw ApiException::validation('邀请团队不存在，请联系管理员', [
                    'registration_token' => ['邀请团队已不可用'],
                ]);
            }
        }

        $username = self::normalizeUsername($payload['username'] ?? '');
        $password = (string) ($payload['password'] ?? '');
        if ($password === '') {
            throw ApiException::validation('密码不能为空', [
                'password' => ['不能为空'],
            ]);
        }

        $exists = Db::table('users')->where('username', $username)->find();
        if ($exists !== null) {
            if ($tokenRow === null || $inviteTeamId <= 0) {
                throw ApiException::validation('用户名已存在', [
                    'username' => ['该用户名已被占用'],
                ]);
            }
            if ((int) ($exists['status'] ?? 0) !== 1) {
                throw ApiException::authForbidden();
            }
            if (!password_verify($password, (string) ($exists['password_hash'] ?? ''))) {
                throw ApiException::validation('用户名或密码错误', [
                    'password' => ['已注册用户请填写当前密码'],
                ]);
            }

            $existingId = (int) $exists['id'];
            $now = date('Y-m-d H:i:s');
            $membership = Db::table('team_members')
                ->where('team_id', $inviteTeamId)
                ->where('user_id', $existingId)
                ->find();
            if ($membership !== null) {
                return self::authPayload($existingId, $inviteTeamId, $username, $now);
            }

            Db::startTrans();
            try {
                Db::table('team_members')->insert([
                    'team_id' => $inviteTeamId,
                    'user_id' => $existingId,
                    'role' => RegistrationTokenService::INVITE_ROLE,
                    'created_at' => $now,
                ]);
                RegistrationTokenService::consume((int) $tokenRow['id']);
                Db::commit();
            } catch (ApiException $exception) {
                Db::rollback();
                throw $exception;
            } catch (Throwable $exception) {
                Db::rollback();
                throw ApiException::validation('加入团队失败，请稍后重试', [], $exception);
            }

            return self::authPayload($existingId, $inviteTeamId, $username, $now);
        }

        $realName = trim((string) ($payload['real_name'] ?? ''));
        $teamName = trim((string) ($payload['team_name'] ?? ''));
        if ($teamName === '') {
            $teamName = $username . '的团队';
        }
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $userId = (int) Db::table('users')->insertGetId([
                'username' => $username,
                'email' => null,
                'phone' => null,
                'real_name' => $realName !== '' ? $realName : null,
                'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
                'status' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inviteTeamId > 0) {
                $teamId = $inviteTeamId;
                $role = RegistrationTokenService::INVITE_ROLE;
            } else {
                $teamId = (int) Db::table('teams')->insertGetId([
                    'name' => $teamName,
                    'owner_id' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $role = 'owner';
            }

            Db::table('team_members')->insert([
                'team_id' => $teamId,
                'user_id' => $userId,
                'role' => $role,
                'created_at' => $now,
            ]);

            if ($tokenRow !== null) {
                RegistrationTokenService::consume((int) $tokenRow['id']);
            }

            Db::commit();
        } catch (ApiException $exception) {
            Db::rollback();
            throw $exception;
        } catch (Throwable $exception) {
            Db::rollback();
            throw ApiException::validation('注册失败，用户名可能已存在', [
                'username' => ['该用户名已被占用'],
            ], $exception);
        }

        return self::authPayload($userId, $teamId, $username, $now);
    }

    public static function login(array $payload): array
    {
        $username = self::normalizeUsername($payload['username'] ?? '');
        $password = (string) ($payload['password'] ?? '');

        $user = Db::table('users')->where('username', $username)->find();
        if ($user === null || !password_verify($password, (string) ($user['password_hash'] ?? ''))) {
            throw ApiException::validation('用户名或密码错误');
        }
        if ((int) ($user['status'] ?? 0) !== 1) {
            throw ApiException::authForbidden();
        }

        $userId = (int) $user['id'];
        $now = date('Y-m-d H:i:s');
        Db::table('users')->where('id', $userId)->update([
            'last_login_at' => $now,
            'updated_at' => $now,
        ]);

        $teams = AccessService::userTeams($userId);
        if ($teams === []) {
            throw ApiException::authForbidden();
        }
        $teamId = (int) ($teams[0]['id'] ?? 0);

        return self::authPayload($userId, $teamId, (string) $user['username'], $now);
    }

    public static function profile(int $userId, int $teamId): array
    {
        $user = Db::table('users')
            ->field('id,username,real_name,email,phone,status')
            ->where('id', $userId)
            ->find();
        if ($user === null) {
            throw ApiException::authRequired();
        }
        if ((int) ($user['status'] ?? 0) !== 1) {
            throw ApiException::authForbidden();
        }

        $teams = AccessService::userTeams($userId);
        $team = null;
        foreach ($teams as $item) {
            if ((int) ($item['id'] ?? 0) === $teamId) {
                $team = $item;
                break;
            }
        }
        if ($team === null) {
            throw ApiException::authForbidden();
        }

        return [
            'user_id' => $userId,
            'team_id' => $teamId,
            'user' => [
                'id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'real_name' => $user['real_name'] ?? null,
                'email' => $user['email'] ?? null,
                'phone' => $user['phone'] ?? null,
                'is_platform_admin' => AccessService::isPlatformAdmin($userId),
            ],
            'team' => [
                'id' => (int) $team['id'],
                'name' => (string) $team['name'],
                'role' => (string) $team['role'],
                'advanced_enabled' => AdvancedService::isEnabled((int) $team['id']),
                'wecom_enabled' => WecomService::isEnabled((int) $team['id']),
            ],
            'teams' => $teams,
            'permissions' => self::permissions((string) $team['role']),
        ];
    }

    private static function authPayload(int $userId, int $teamId, string $username, string $now): array
    {
        $role = AccessService::teamRole($userId, $teamId) ?? 'owner';
        $token = JwtService::issue([
            'sub' => $userId,
            'username' => $username,
            'team_id' => $teamId,
            'role' => $role,
        ], (string) setting('JWT_SECRET', 'change-me'), (int) setting('JWT_TTL', 7200), (string) setting('JWT_ALG', 'HS256'));

        return [
            'token' => $token,
            'user' => [
                'id' => $userId,
                'username' => $username,
                'real_name' => self::realName($userId),
                'is_platform_admin' => AccessService::isPlatformAdmin($userId),
            ],
            'team' => [
                'id' => $teamId,
                'name' => self::teamName($teamId),
                'role' => $role,
            ],
            'teams' => AccessService::userTeams($userId),
        ];
    }

    private static function normalizeUsername(mixed $value): string
    {
        $username = strtolower(trim((string) $value));
        if ($username === '' || strlen($username) > 64) {
            throw ApiException::validation('用户名需为 1~64 位字符', [
                'username' => ['不能为空且长度不能超过 64'],
            ]);
        }

        return $username;
    }

    private static function realName(int $userId): ?string
    {
        $row = Db::table('users')->field('real_name')->where('id', $userId)->find();
        return $row === null ? null : ($row['real_name'] ?? null);
    }

    private static function teamName(int $teamId): string
    {
        $row = Db::table('teams')->field('name')->where('id', $teamId)->find();
        return $row === null ? '' : (string) ($row['name'] ?? '');
    }

    private static function permissions(string $role): array
    {
        $base = ['survey:view'];
        if (in_array($role, ['analyst', 'editor', 'owner'], true)) {
            $base[] = 'survey:analyze';
            $base[] = 'response:view';
        }
        if (in_array($role, ['editor', 'owner'], true)) {
            $base[] = 'survey:create';
            $base[] = 'survey:edit';
            $base[] = 'survey:publish';
            $base[] = 'survey:request_approval';
        }
        if ($role === 'owner') {
            $base[] = 'team:manage';
            $base[] = 'approval:decide';
            $base[] = 'survey:delete';
        }

        return $base;
    }
}
