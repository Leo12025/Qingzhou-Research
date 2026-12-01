<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class PlatformSettingsService
{
    public const DEFAULTS = [
        'site_name' => '轻舟调研',
        'registration_mode' => 'open',
        'answer_theme' => [
            'background_color' => '#f5f7fb',
            'font_family' => 'system-ui, sans-serif',
            'font_size' => '16px',
            'color' => '#1f2937',
            'letter_spacing' => '0',
            'text_align' => 'left',
        ],
    ];

    private const MODES = ['open', 'closed', 'invite', 'link'];

    private const THEME_KEYS = [
        'background_color', 'font_family', 'font_size', 'color', 'letter_spacing', 'text_align',
    ];

    public static function all(): array
    {
        $settings = self::DEFAULTS;
        $rows = Db::table('platform_settings')
            ->where('scope', 'platform')
            ->where('scope_id', 0)
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $key = (string) ($row['config_key'] ?? '');
            if ($key === '') {
                continue;
            }
            $settings[$key] = json_decode((string) ($row['value_json'] ?? 'null'), true);
        }

        return $settings;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $settings = self::all();

        return array_key_exists($key, $settings) ? $settings[$key] : $default;
    }

    public static function registrationMode(): string
    {
        return (string) self::get('registration_mode', self::DEFAULTS['registration_mode']);
    }

    public static function answerTheme(): array
    {
        $theme = self::get('answer_theme', self::DEFAULTS['answer_theme']);

        return is_array($theme) ? $theme : self::DEFAULTS['answer_theme'];
    }

    public static function save(int $userId, array $payload): array
    {
        AccessService::assertPlatformAdmin($userId);

        $updates = [];
        if (array_key_exists('site_name', $payload)) {
            $siteName = trim((string) $payload['site_name']);
            if ($siteName === '' || mb_strlen($siteName) > 128) {
                throw ApiException::validation('平台名称无效', ['site_name' => ['请输入 1-128 个字符']]);
            }
            $updates['site_name'] = $siteName;
        }
        if (array_key_exists('registration_mode', $payload)) {
            $mode = (string) $payload['registration_mode'];
            if (!in_array($mode, self::MODES, true)) {
                throw ApiException::validation('注册方式无效', ['registration_mode' => ['可选值：open/closed/invite/link']]);
            }
            $updates['registration_mode'] = $mode;
        }
        if (array_key_exists('answer_theme', $payload)) {
            if (!is_array($payload['answer_theme'])) {
                throw ApiException::validation('答卷样式格式错误', ['answer_theme' => ['必须是对象']]);
            }
            $theme = self::DEFAULTS['answer_theme'];
            foreach ($payload['answer_theme'] as $key => $value) {
                if (!in_array((string) $key, self::THEME_KEYS, true)) {
                    throw ApiException::validation('答卷样式包含未知字段', ['answer_theme' => ['未知字段：' . $key]]);
                }
                $theme[(string) $key] = self::validateThemeValue((string) $key, $value);
            }
            $updates['answer_theme'] = $theme;
        }
        if ($updates === []) {
            throw ApiException::validation('没有可保存的设置');
        }

        foreach ($updates as $key => $value) {
            $row = Db::table('platform_settings')
                ->where('scope', 'platform')
                ->where('scope_id', 0)
                ->where('config_key', $key)
                ->find();
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($row === null) {
                Db::table('platform_settings')->insert([
                    'scope' => 'platform',
                    'scope_id' => 0,
                    'config_key' => $key,
                    'value_json' => $encoded,
                    'description' => '',
                ]);
            } else {
                Db::table('platform_settings')
                    ->where('id', (int) $row['id'])
                    ->update(['value_json' => $encoded, 'updated_at' => date('Y-m-d H:i:s')]);
            }
        }

        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => null,
            'action' => 'tenant_settings_update',
            'target' => 'platform',
            'detail_json' => json_encode(['keys' => array_keys($updates)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return self::all();
    }

    private static function validateThemeValue(string $key, mixed $value): string
    {
        if (!is_scalar($value)) {
            throw ApiException::validation('答卷样式值无效', ['answer_theme' => [$key . ' 必须是文本']]);
        }
        $text = trim((string) $value);
        if ($text === '' || mb_strlen($text) > 128) {
            throw ApiException::validation('答卷样式值无效', ['answer_theme' => [$key . ' 必须是 1-128 个字符']]);
        }
        if (in_array($key, ['background_color', 'color'], true) && !preg_match('/^#[0-9A-Fa-f]{6}$/', $text)) {
            throw ApiException::validation('答卷样式值无效', ['answer_theme' => [$key . ' 必须是 #RRGGBB 格式']]);
        }
        if ($key === 'font_family' && !preg_match('/^[\p{L}\p{N} ,\'\"\-\.]+$/u', $text)) {
            throw ApiException::validation('答卷样式值无效', ['answer_theme' => ['字体包含不支持的字符']]);
        }
        if ($key === 'font_size' && !preg_match('/^\d{1,3}(px|rem|em)$/', $text)) {
            throw ApiException::validation('答卷样式值无效', ['answer_theme' => ['字体大小必须是数字加 px/rem/em']]);
        }
        if ($key === 'letter_spacing' && !preg_match('/^-?\d{1,3}(px|rem|em)?$/', $text)) {
            throw ApiException::validation('答卷样式值无效', ['answer_theme' => ['字间距必须是数字加 px/rem/em']]);
        }
        if ($key === 'text_align' && !in_array($text, ['left', 'center', 'right', 'justify'], true)) {
            throw ApiException::validation('答卷样式值无效', ['answer_theme' => ['对齐方式无效']]);
        }

        return $text;
    }
}
