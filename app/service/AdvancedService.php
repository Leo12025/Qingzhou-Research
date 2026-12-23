<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class AdvancedService
{
    public static function isEnabled(int $teamId): bool
    {
        return self::status($teamId)['effective'];
    }

    public static function assertEnabled(int $teamId): void
    {
        if (!self::isEnabled($teamId)) {
            throw ApiException::of('ADVANCED_DISABLED', '当前团队未开通高级功能，请联系平台管理员在租户中心开通', 403);
        }
    }

    /**
     * 高级功能到期后，已发布的考试直接停止作答入口（相当于暂停填写）。
     * 续期后自动恢复，无需修改问卷状态。
     */
    public static function assertAnsweringAllowed(array $survey): void
    {
        if ((string) ($survey['type'] ?? '') !== 'exam') {
            return;
        }
        if (self::isEnabled((int) ($survey['team_id'] ?? 0))) {
            return;
        }

        throw ApiException::of('ADVANCED_EXPIRED', '问卷已暂停填写（高级功能已到期），请联系管理员', 403);
    }

    public static function status(int $teamId): array
    {
        $empty = ['enabled' => false, 'expired' => false, 'expires_at' => null, 'effective' => false];
        if ($teamId <= 0) {
            return $empty;
        }

        $row = Db::table('teams')
            ->field('advanced_enabled,advanced_expires_at')
            ->where('id', $teamId)
            ->find();
        if ($row === null) {
            return $empty;
        }

        $enabled = (int) ($row['advanced_enabled'] ?? 0) === 1;
        $expiresAt = $row['advanced_expires_at'] ?? null;
        $expiresAt = $expiresAt === null ? null : trim((string) $expiresAt);
        if ($expiresAt === '') {
            $expiresAt = null;
        }
        $expired = $enabled && $expiresAt !== null && !self::notExpired($expiresAt);

        return [
            'enabled' => $enabled,
            'expired' => $expired,
            'expires_at' => $expiresAt,
            'effective' => $enabled && !$expired,
        ];
    }

    private static function notExpired(string $expiresAt): bool
    {
        $timestamp = strtotime($expiresAt);

        return $timestamp !== false && $timestamp > time();
    }
}
