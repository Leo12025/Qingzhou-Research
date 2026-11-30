<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use RuntimeException;

final class CryptoService
{
    private const METHOD = 'aes-256-cbc';

    public static function encrypt(string $plain, string $key): string
    {
        self::assertKey($key);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, self::METHOD, $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            throw new RuntimeException('敏感字段加密失败');
        }

        return base64_encode($iv . $cipher);
    }

    public static function decrypt(string $payload, string $key): string
    {
        self::assertKey($key);
        $decoded = base64_decode($payload, true);
        if ($decoded === false || strlen($decoded) <= 16) {
            throw new RuntimeException('敏感字段密文格式错误');
        }

        $plain = openssl_decrypt(
            substr($decoded, 16),
            self::METHOD,
            $key,
            OPENSSL_RAW_DATA,
            substr($decoded, 0, 16)
        );
        if ($plain === false) {
            throw new RuntimeException('敏感字段解密失败');
        }

        return $plain;
    }

    public static function mask(string $type, string $value): string
    {
        if ($type === 'email') {
            [$local, $domain] = array_pad(explode('@', $value, 2), 2, '');
            $visible = substr($local, 0, 1);
            return $visible . str_repeat('*', max(1, strlen($local) - 1)) . '@' . $domain;
        }

        if ($type === 'phone' && strlen($value) >= 7) {
            return substr($value, 0, 3) . '****' . substr($value, -4);
        }

        if ($type === 'id_card' && strlen($value) >= 10) {
            return substr($value, 0, 6) . '****' . substr($value, -4);
        }

        if (strlen($value) <= 4) {
            return str_repeat('*', strlen($value));
        }

        return substr($value, 0, 2) . str_repeat('*', min(4, strlen($value) - 4)) . substr($value, -2);
    }

    public static function isSensitive(string $type): bool
    {
        return in_array($type, ['phone', 'id_card', 'email'], true);
    }

    private static function assertKey(string $key): void
    {
        if (strlen($key) !== 32) {
            throw ApiException::of('INTERNAL_ERROR', 'APP_KEY 必须为 32 字节', 500);
        }
    }
}
