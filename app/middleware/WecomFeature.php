<?php

declare(strict_types=1);

namespace app\middleware;

use app\exception\ApiException;
use app\service\WecomService;
use Closure;
use think\Request;
use think\Response;

final class WecomFeature
{
    public function handle(Request $request, Closure $next)
    {
        $teamId = (int) $request->api_team_id;
        if ($teamId <= 0) {
            throw ApiException::authForbidden();
        }

        if (!WecomService::isEnabled($teamId)) {
            throw ApiException::of('WECOM_DISABLED', '企业微信功能未启用，请联系平台管理员在租户中心开通', 403);
        }

        return $next($request);
    }
}
