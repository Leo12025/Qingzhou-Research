<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

final class JwtService
{
    public static function issue(
        array $claims,
        string $secret,
        int $ttl = 7200,
        string $algorithm = 'HS256'
    ): string {
        self::assertSecret($secret, $algorithm);

        $now = time();
        $payload = array_merge($claims, [
            'iat' => $now,
            'exp' => $now + $ttl,
        ]);

        return JWT::encode($payload, $secret, $algorithm);
    }

    public static function parse(string $token, string $secret, string $algorithm = 'HS256'): array
    {
        if ($token === '') {
            throw ApiException::authRequired();
        }

        self::assertSecret($secret, $algorithm);

        JWT::$leeway = 60;

        try {
            $decoded = JWT::decode($token, new Key($secret, $algorithm));
        } catch (ExpiredException $exception) {
            throw ApiException::tokenExpired();
        } catch (Throwable $exception) {
            throw new ApiException('AUTH_REQUIRED', '请先登录', 401, [], $exception);
        }

        $claims = (array) $decoded;
        if (empty($claims['sub'])) {
            throw ApiException::authRequired();
        }

        return $claims;
    }

    private static function assertSecret(string $secret, string $algorithm): void
    {
        if (str_starts_with($algorithm, 'HS') && strlen($secret) < 32) {
            throw ApiException::of('INTERNAL_ERROR', 'JWT 密钥长度不足，至少需要 32 字节', 500);
        }
    }
}
