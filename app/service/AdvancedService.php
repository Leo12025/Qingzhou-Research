<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class AdvancedService
{
    public static function isEnabled(int $teamId): bool
    {
        if ($teamId <= 0) {
            return false;
        }

        return (int) Db::table('teams')->where('id', $teamId)->value('advanced_enabled') === 1;
    }

    public static function assertEnabled(int $teamId): void
    {
        if (!self::isEnabled($teamId)) {
            throw ApiException::of('ADVANCED_DISABLED', '当前团队未开通高级功能，请联系平台管理员在租户中心开通', 403);
        }
    }
}
