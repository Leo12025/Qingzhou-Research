<?php

declare(strict_types=1);

namespace app\middleware;

use app\exception\ApiException;
use app\service\AccessService;
use app\service\JwtService;
use Closure;
use think\Request;

class Authenticate
{
    public function handle(Request $request, Closure $next)
    {
        $authorization = trim((string) $request->header('Authorization', ''));
        if (str_starts_with($authorization, 'Bearer ')) {
            $token = trim(substr($authorization, 7));
        } else {
            $token = trim((string) $request->cookie('wj_admin_token', ''));
        }
        if ($token === '') {
            throw ApiException::authRequired();
        }
        $secret = (string) setting('JWT_SECRET', 'change-me');
        $algorithm = (string) setting('JWT_ALG', 'HS256');
        $claims = JwtService::parse($token, $secret, $algorithm);

        $userId = (int) ($claims['sub'] ?? 0);
        $teamId = (int) ($claims['team_id'] ?? 0);
        if ($userId <= 0) {
            throw ApiException::authRequired();
        }
        if (!AccessService::userIsActive($userId)) {
            throw ApiException::authForbidden();
        }

        $requestedTeamId = (int) $request->header('X-Team-Id', '');
        if ($requestedTeamId > 0) {
            if (!AccessService::teamRoleAtLeast($userId, $requestedTeamId, 'viewer')) {
                throw ApiException::authForbidden();
            }
            $teamId = $requestedTeamId;
        } elseif ($teamId <= 0) {
            $teams = AccessService::userTeams($userId);
            if ($teams === []) {
                throw ApiException::authForbidden();
            }
            $teamId = (int) ($teams[0]['id'] ?? 0);
        }

        if ($teamId <= 0 || !AccessService::teamRoleAtLeast($userId, $teamId, 'viewer')) {
            throw ApiException::authForbidden();
        }

        $request->api_user_id = $userId;
        $request->api_team_id = $teamId;
        $request->api_role = AccessService::teamRole($userId, $teamId);
        $request->api_claims = $claims;

        return $next($request);
    }
}
