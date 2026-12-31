<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\support\ApiResponse;
use think\facade\Cookie;
use think\Request;
use think\Response;

abstract class ApiController extends BaseController
{
    protected const ADMIN_TOKEN_COOKIE = 'wj_admin_token';
    protected const ANSWER_SESSION_COOKIE = 'wj_answer_sessions';

    protected function issueAdminTokenCookie(string $token): void
    {
        Cookie::set(self::ADMIN_TOKEN_COOKIE, $token, [
            'expire' => (int) setting('JWT_TTL', 7200),
            'httponly' => true,
            'secure' => $this->request->isSsl(),
            'samesite' => 'Lax',
        ]);
    }

    protected function clearAdminTokenCookie(): void
    {
        Cookie::delete(self::ADMIN_TOKEN_COOKIE, [
            'httponly' => true,
            'secure' => $this->request->isSsl(),
            'samesite' => 'Lax',
        ]);
    }

    protected function rememberAnswerSession(string $hash, string $token): void
    {
        if ($hash === '' || $token === '' || headers_sent()) {
            return;
        }

        $sessions = self::decodeAnswerSessions((string) $this->request->cookie(self::ANSWER_SESSION_COOKIE, ''));
        $sessions[$hash] = $token;
        if (count($sessions) > 20) {
            $sessions = array_slice($sessions, -20, null, true);
        }

        setcookie(self::ANSWER_SESSION_COOKIE, (string) json_encode($sessions, JSON_UNESCAPED_SLASHES), [
            'expires' => time() + 7 * 86400,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $this->request->isSsl(),
        ]);
    }

    public static function forgetAnswerSession(Request $request, string $hash): void
    {
        if ($hash === '' || headers_sent()) {
            return;
        }

        $sessions = self::decodeAnswerSessions((string) $request->cookie(self::ANSWER_SESSION_COOKIE, ''));
        unset($sessions[$hash]);

        setcookie(
            self::ANSWER_SESSION_COOKIE,
            $sessions === [] ? '' : (string) json_encode($sessions, JSON_UNESCAPED_SLASHES),
            [
                'expires' => $sessions === [] ? time() - 3600 : time() + 7 * 86400,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => $request->isSsl(),
            ]
        );
    }

    protected function answerSessionToken(string $routeToken = ''): string
    {
        if ($routeToken !== '') {
            return $routeToken;
        }

        $headerToken = trim((string) $this->request->header('X-Answer-Session', ''));
        if (preg_match('/^[A-Za-z0-9_-]{8,128}$/', $headerToken) === 1) {
            return $headerToken;
        }

        $sessions = self::decodeAnswerSessions((string) $this->request->cookie(self::ANSWER_SESSION_COOKIE, ''));
        if ($sessions === []) {
            return '';
        }

        $hash = trim((string) $this->request->header('X-Share-Hash', ''));
        if ($hash !== '' && isset($sessions[$hash])) {
            return (string) $sessions[$hash];
        }
        if ($hash === '' && count($sessions) === 1) {
            return (string) reset($sessions);
        }

        return '';
    }

    private static function decodeAnswerSessions(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $sessions = json_decode($raw, true);
        if (!is_array($sessions)) {
            $sessions = json_decode(rawurldecode($raw), true);
        }

        return is_array($sessions) ? $sessions : [];
    }

    protected function traceId(): string
    {
        return (string) $this->request->trace_id;
    }

    protected function userId(): int
    {
        return (int) $this->request->api_user_id;
    }

    protected function teamId(): int
    {
        return (int) $this->request->api_team_id;
    }

    protected function success(mixed $data = null, string $message = 'ok', int $status = 200): Response
    {
        return ApiResponse::success($data, $message, $status, $this->traceId());
    }

    protected function paginate(array $items, int $total, int $page, int $perPage): Response
    {
        return ApiResponse::paginate($items, $total, $page, $perPage, $this->traceId());
    }
}
