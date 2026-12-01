<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class RegistrationTokenService
{
    private const KINDS = ['invite', 'link'];

    public const INVITE_ROLE = 'editor';

    public static function index(int $userId, int $teamId): array
    {
        AccessService::assertManager($userId, $teamId);

        $rows = Db::table('registration_tokens')
            ->field('id,kind,status,max_uses,used_count,expires_at,note,team_id,created_by,created_at,updated_at')
            ->where('team_id', $teamId)
            ->order('id', 'desc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            $data = is_array($row) ? $row : $row->toArray();
            $data['max_uses'] = (int) $data['max_uses'];
            $data['used_count'] = (int) $data['used_count'];

            return $data;
        }, $rows);
    }

    public static function create(int $userId, int $teamId, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);

        $kind = (string) ($payload['kind'] ?? 'invite');
        if (!in_array($kind, self::KINDS, true)) {
            throw ApiException::validation('令牌类型无效', ['kind' => ['可选值：invite/link']]);
        }
        $maxUses = (int) ($payload['max_uses'] ?? ($kind === 'invite' ? 1 : 100));
        if ($maxUses < 1 || $maxUses > 10000) {
            throw ApiException::validation('可用次数无效', ['max_uses' => ['请输入 1-10000']]);
        }
        $expiresAt = self::normalizeExpiry($payload['expires_at'] ?? null);
        $note = trim((string) ($payload['note'] ?? ''));
        if (mb_strlen($note) > 255) {
            throw ApiException::validation('备注过长', ['note' => ['最多 255 个字符']]);
        }

        $token = bin2hex(random_bytes(16));
        $id = (int) Db::table('registration_tokens')->insertGetId([
            'token_hash' => hash('sha256', $token),
            'kind' => $kind,
            'status' => 'active',
            'max_uses' => $maxUses,
            'used_count' => 0,
            'expires_at' => $expiresAt,
            'note' => $note !== '' ? $note : null,
            'created_by' => $userId,
            'team_id' => $teamId,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::audit($userId, $teamId, 'registration_token_created', ['id' => $id, 'kind' => $kind]);

        return ['id' => $id, 'token' => $token, 'kind' => $kind, 'max_uses' => $maxUses];
    }

    public static function disable(int $userId, int $teamId, int $id): array
    {
        AccessService::assertManager($userId, $teamId);

        $row = Db::table('registration_tokens')
            ->where('id', $id)
            ->where('team_id', $teamId)
            ->find();
        if ($row === null) {
            throw ApiException::validation('注册令牌不存在');
        }
        Db::table('registration_tokens')->where('id', $id)->update([
            'status' => 'disabled',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::audit($userId, $teamId, 'registration_token_disabled', ['id' => $id]);

        return ['id' => $id, 'status' => 'disabled'];
    }

    public static function assertUsable(string $token, string $kind): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw ApiException::authForbidden();
        }
        $token = trim($token);
        if ($token === '') {
            throw ApiException::validation('请输入注册令牌', ['registration_token' => ['不能为空']]);
        }
        $row = Db::table('registration_tokens')->where('token_hash', hash('sha256', $token))->find();
        if (
            $row === null
            || (string) $row['status'] !== 'active'
            || (string) $row['kind'] !== $kind
            || (int) $row['used_count'] >= (int) $row['max_uses']
            || self::expired((string) ($row['expires_at'] ?? ''))
        ) {
            throw ApiException::validation('注册令牌无效或已过期', ['registration_token' => ['请检查令牌或联系管理员']]);
        }

        return is_array($row) ? $row : $row->toArray();
    }

    public static function preview(string $token, string $kind): ?array
    {
        try {
            $row = self::assertUsable($token, $kind);
        } catch (ApiException $exception) {
            return null;
        }
        $teamId = (int) ($row['team_id'] ?? 0);
        if ($teamId <= 0) {
            return null;
        }
        $team = Db::table('teams')->field('id,name')->where('id', $teamId)->find();
        if ($team === null) {
            return null;
        }

        return [
            'id' => (int) $team['id'],
            'name' => (string) $team['name'],
            'role' => self::INVITE_ROLE,
        ];
    }

    public static function consume(int $tokenId, string $kind): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw ApiException::authForbidden();
        }
        $affected = Db::table('registration_tokens')
            ->where('id', $tokenId)
            ->where('kind', $kind)
            ->where('status', 'active')
            ->where('used_count', '<', Db::raw('max_uses'))
            ->whereRaw('(expires_at IS NULL OR expires_at > ?)', [date('Y-m-d H:i:s')])
            ->update([
                'used_count' => Db::raw('used_count+1'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        if ($affected !== 1) {
            throw ApiException::validation('注册令牌已被使用或已过期', ['registration_token' => ['请获取新的令牌']]);
        }
    }

    private static function normalizeExpiry(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $timestamp = strtotime((string) $value);
        if ($timestamp === false || $timestamp <= time()) {
            throw ApiException::validation('过期时间无效', ['expires_at' => ['请输入未来的时间']]);
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    private static function expired(string $expiresAt): bool
    {
        if ($expiresAt === '') {
            return false;
        }
        $timestamp = strtotime($expiresAt);

        return $timestamp !== false && $timestamp <= time();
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
