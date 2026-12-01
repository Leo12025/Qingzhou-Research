<?php

declare(strict_types=1);

namespace app\service;

use RuntimeException;

final class CryptoService
{
    private const METHOD = 'aes-256-gcm';
    private const LEGACY_METHOD = 'aes-256-cbc';
    private const GCM_PREFIX = "v2\0";

    public static function encrypt(string $plain, string $key): string
    {
        $key = self::deriveKey($key);
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::METHOD, $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false || $tag === '') {
            throw new RuntimeException('敏感字段加密失败');
        }

        return base64_encode(self::GCM_PREFIX . $nonce . $tag . $cipher);
    }

    public static function decrypt(string $payload, string $key): string
    {
        $decoded = base64_decode($payload, true);
        if ($decoded === false || strlen($decoded) <= 16) {
            throw new RuntimeException('敏感字段密文格式错误');
        }

        if (str_starts_with($decoded, self::GCM_PREFIX)) {
            $offset = strlen(self::GCM_PREFIX);
            if (strlen($decoded) <= $offset + 28) {
                throw new RuntimeException('敏感字段密文格式错误');
            }
            $nonce = substr($decoded, $offset, 12);
            $tag = substr($decoded, $offset + 12, 16);
            $cipher = substr($decoded, $offset + 28);
            $plain = openssl_decrypt(
                $cipher,
                self::METHOD,
                self::deriveKey($key),
                OPENSSL_RAW_DATA,
                $nonce,
                $tag
            );
            if ($plain === false) {
                throw new RuntimeException('敏感字段解密失败');
            }

            return $plain;
        }

        $plain = openssl_decrypt(
            substr($decoded, 16),
            self::LEGACY_METHOD,
            self::normalizeKey($key),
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

    private static function deriveKey(string $key): string
    {
        return hash_hmac('sha256', 'crypto:aes-gcm', $key, true);
    }

    private static function normalizeKey(string $key): string
    {
        return strlen($key) === 32 ? $key : hash('sha256', $key, true);
    }
}
