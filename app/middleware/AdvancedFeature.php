<?php

declare(strict_types=1);

namespace app\middleware;

use app\service\AdvancedService;
use Closure;
use think\Request;
use think\Response;

final class AdvancedFeature
{
    public function handle(Request $request, Closure $next)
    {
        AdvancedService::assertEnabled((int) $request->api_team_id);

        return $next($request);
    }
}
