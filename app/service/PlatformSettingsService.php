<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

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
        'ai_config' => [
            'enabled' => true,
            'provider' => 'local',
            'model' => '',
            'base_url' => '',
            'api_key_set' => false,
            'timeout_ms' => 30000,
            'quota_per_day' => 0,
            'allow_external' => false,
            'trust_method' => 'object_storage',
        ],
    ];

    private const MODES = ['open', 'closed'];

    private const THEME_KEYS = [
        'background_color', 'font_family', 'font_size', 'color', 'letter_spacing', 'text_align',
    ];

    public const SURVEY_THEME_KEYS = [
        'color', 'background_color', 'header_text', 'header_background',
        'font_family', 'font_size', 'text_color', 'letter_spacing', 'text_align',
        'logo_attachment_id',
    ];

    public const SURVEY_THEME_DEFAULTS = [
        'color' => '',
        'background_color' => '',
        'header_text' => '',
        'header_background' => '',
        'font_family' => '',
        'font_size' => '',
        'text_color' => '',
        'letter_spacing' => '',
        'text_align' => '',
        'logo_attachment_id' => 0,
    ];

    private const AI_PROVIDERS = ['local', 'external'];
    private const TRUST_METHODS = ['object_storage', 'email', 'worm', 'chain'];

    public static function all(): array
    {
        $settings = self::load('platform', 0);
        $settings['ai_config'] = self::publicAiConfig(self::aiConfig(null));

        return $settings;
    }

    public static function teamAll(int $teamId): array
    {
        $settings = self::load('team', $teamId);
        $settings['ai_config'] = self::publicAiConfig(self::aiConfig($teamId));
        $overrides = self::teamAnswerThemeOverrides($teamId);
        $settings['answer_theme'] = self::teamAnswerTheme($teamId);
        $settings['answer_theme_overrides'] = $overrides;

        return $settings;
    }

    public static function teamAnswerTheme(int $teamId): array
    {
        $theme = self::answerTheme();
        if (!AdvancedService::isEnabled($teamId)) {
            return $theme;
        }

        return array_merge($theme, self::teamAnswerThemeOverrides($teamId));
    }

    private static function teamAnswerThemeOverrides(int $teamId): array
    {
        if (!AdvancedService::isEnabled($teamId)) {
            return [];
        }
        $values = self::readValues('team', $teamId);
        $theme = is_array($values['answer_theme'] ?? null) ? $values['answer_theme'] : [];
        $result = [];
        foreach ($theme as $key => $value) {
            if (in_array((string) $key, self::THEME_KEYS, true)) {
                $result[(string) $key] = (string) $value;
            }
        }

        return $result;
    }

    private static function load(string $scope, int $scopeId): array
    {
        $settings = self::DEFAULTS;
        foreach (self::readValues($scope, $scopeId) as $key => $value) {
            $settings[$key] = is_array($value) ? array_merge(
                is_array($settings[$key] ?? null) ? $settings[$key] : [],
                $value
            ) : $value;
        }
        if (isset($settings['registration_mode'])) {
            $settings['registration_mode'] = self::normalizeRegistrationMode((string) $settings['registration_mode']);
        }

        return $settings;
    }

    private static function readValues(string $scope, int $scopeId): array
    {
        $values = [];
        $rows = Db::table('platform_settings')
            ->where('scope', $scope)
            ->where('scope_id', $scopeId)
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $key = (string) ($row['config_key'] ?? '');
            if ($key === '') {
                continue;
            }
            $values[$key] = json_decode((string) ($row['value_json'] ?? 'null'), true);
        }

        return $values;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $settings = self::all();

        return array_key_exists($key, $settings) ? $settings[$key] : $default;
    }

    public static function registrationMode(): string
    {
        return self::normalizeRegistrationMode((string) self::get('registration_mode', self::DEFAULTS['registration_mode']));
    }

    private static function normalizeRegistrationMode(string $mode): string
    {
        if ($mode === 'invite' || $mode === 'link') {
            return 'closed';
        }

        return in_array($mode, self::MODES, true) ? $mode : self::DEFAULTS['registration_mode'];
    }

    public static function answerTheme(): array
    {
        $theme = self::get('answer_theme', self::DEFAULTS['answer_theme']);

        return is_array($theme) ? $theme : self::DEFAULTS['answer_theme'];
    }

    public static function aiConfig(?int $teamId = null): array
    {
        $platform = self::readValues('platform', 0);
        $raw = is_array($platform['ai_config'] ?? null) ? $platform['ai_config'] : [];
        $config = array_merge(self::DEFAULTS['ai_config'], $raw);
        if ($teamId !== null && $teamId > 0) {
            $team = self::readValues('team', $teamId);
            if (isset($team['ai_config']) && is_array($team['ai_config'])) {
                $config = array_merge($config, $team['ai_config']);
            }
        }
        unset($config['api_key_set'], $config['api_key']);
        $config['api_key'] = '';
        if (!empty($config['api_key_encrypted'])) {
            try {
                $config['api_key'] = CryptoService::decrypt(
                    (string) $config['api_key_encrypted'],
                    (string) setting('APP_KEY', '')
                );
            } catch (Throwable $exception) {
                $config['api_key'] = '';
            }
        }

        return $config;
    }

    public static function publicAiConfig(array $config): array
    {
        $public = array_merge(self::DEFAULTS['ai_config'], $config);
        unset($public['api_key'], $public['api_key_encrypted']);
        $public['api_key_set'] = !empty($config['api_key_encrypted']);

        return $public;
    }

    public static function normalizeAiConfig(array $payload, array $current = []): array
    {
        $config = array_merge(self::DEFAULTS['ai_config'], $current);
        unset($config['api_key_set'], $config['api_key']);

        $config['enabled'] = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : (bool) $config['enabled'];
        $provider = array_key_exists('provider', $payload) ? trim((string) $payload['provider']) : (string) $config['provider'];
        if (!in_array($provider, self::AI_PROVIDERS, true)) {
            throw ApiException::validation('AI 配置无效', ['ai_config' => ['供应商仅支持 local 或 external']]);
        }
        $config['provider'] = $provider;
        foreach (['model', 'base_url'] as $key) {
            if (array_key_exists($key, $payload)) {
                $config[$key] = trim((string) $payload[$key]);
                if (mb_strlen($config[$key]) > ($key === 'base_url' ? 255 : 128)) {
                    throw ApiException::validation('AI 配置无效', ['ai_config' => [$key . ' 过长']]);
                }
            }
        }
        if ($config['provider'] === 'external' && $config['base_url'] !== ''
            && !preg_match('#^https?://#i', $config['base_url'])) {
            throw ApiException::validation('AI 配置无效', ['ai_config' => ['接口地址必须以 http:// 或 https:// 开头']]);
        }
        $config['timeout_ms'] = array_key_exists('timeout_ms', $payload)
            ? max(1000, min(120000, (int) $payload['timeout_ms'])) : (int) $config['timeout_ms'];
        $config['quota_per_day'] = array_key_exists('quota_per_day', $payload)
            ? max(0, (int) $payload['quota_per_day']) : (int) $config['quota_per_day'];
        $config['allow_external'] = array_key_exists('allow_external', $payload)
            ? (bool) $payload['allow_external'] : (bool) $config['allow_external'];
        $trustMethod = array_key_exists('trust_method', $payload)
            ? trim((string) $payload['trust_method']) : (string) $config['trust_method'];
        if (!in_array($trustMethod, self::TRUST_METHODS, true)) {
            throw ApiException::validation('AI 配置无效', ['ai_config' => ['可信链默认存证方式无效']]);
        }
        $config['trust_method'] = $trustMethod;

        if (!empty($payload['clear_api_key'])) {
            $config['api_key_encrypted'] = '';
        } elseif (array_key_exists('api_key', $payload) && trim((string) $payload['api_key']) !== '') {
            $apiKey = trim((string) $payload['api_key']);
            if (mb_strlen($apiKey) > 512) {
                throw ApiException::validation('AI 配置无效', ['ai_config' => ['密钥过长']]);
            }
            $config['api_key_encrypted'] = CryptoService::encrypt($apiKey, (string) setting('APP_KEY', ''));
        }

        return $config;
    }

    public static function teamSave(int $teamId, int $userId, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);
        AdvancedService::assertEnabled($teamId);
        if (!array_key_exists('ai_config', $payload) && !array_key_exists('answer_theme', $payload)) {
            throw ApiException::validation('没有可保存的设置');
        }
        $updates = $payload['ai_config'] ?? null;
        if ($updates !== null) {
            if (!is_array($updates)) {
                throw ApiException::validation('AI 配置格式错误', ['ai_config' => ['必须是对象']]);
            }
            $config = self::normalizeAiConfig($updates, self::aiConfig($teamId));
            self::persist('team', $teamId, 'ai_config', $config);
        }
        if (array_key_exists('answer_theme', $payload)) {
            if (!is_array($payload['answer_theme'])) {
                throw ApiException::validation('答卷样式格式错误', ['answer_theme' => ['必须是对象']]);
            }
            $ownTheme = self::teamAnswerThemeOverrides($teamId);
            foreach ($payload['answer_theme'] as $key => $value) {
                $key = (string) $key;
                if (!in_array($key, self::THEME_KEYS, true)) {
                    throw ApiException::validation('答卷样式包含未知字段', ['answer_theme' => ['未知字段：' . $key]]);
                }
                $text = is_scalar($value) || $value === null ? trim((string) $value) : '';
                if ($text === '') {
                    unset($ownTheme[$key]);
                    continue;
                }
                $ownTheme[$key] = self::validateThemeValue($key, $text);
            }
            self::persist('team', $teamId, 'answer_theme', $ownTheme);
        }
        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => null,
            'action' => 'team_ai_config_update',
            'target' => 'team:' . $teamId,
            'detail_json' => json_encode(['keys' => array_keys($payload)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return self::teamAll($teamId);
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
            if (!in_array($mode, ['open', 'closed', 'invite', 'link'], true)) {
                throw ApiException::validation('注册方式无效', ['registration_mode' => ['可选值：open/closed']]);
            }
            $updates['registration_mode'] = self::normalizeRegistrationMode($mode);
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
        if (array_key_exists('ai_config', $payload)) {
            if (!is_array($payload['ai_config'])) {
                throw ApiException::validation('AI 配置格式错误', ['ai_config' => ['必须是对象']]);
            }
            $current = self::load('platform', 0)['ai_config'] ?? [];
            $updates['ai_config'] = self::normalizeAiConfig(
                $payload['ai_config'],
                is_array($current) ? $current : []
            );
        }
        if ($updates === []) {
            throw ApiException::validation('没有可保存的设置');
        }

        foreach ($updates as $key => $value) {
            self::persist('platform', 0, $key, $value);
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

    private static function persist(string $scope, int $scopeId, string $key, mixed $value): void
    {
        $row = Db::table('platform_settings')
            ->where('scope', $scope)
            ->where('scope_id', $scopeId)
            ->where('config_key', $key)
            ->find();
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($row === null) {
            Db::table('platform_settings')->insert([
                'scope' => $scope,
                'scope_id' => $scopeId,
                'config_key' => $key,
                'value_json' => $encoded,
                'description' => '',
            ]);

            return;
        }
        Db::table('platform_settings')
            ->where('id', (int) $row['id'])
            ->update(['value_json' => $encoded, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    public static function normalizeSurveyTheme(array $theme): array
    {
        $normalized = self::SURVEY_THEME_DEFAULTS;
        foreach ($theme as $key => $value) {
            $key = (string) $key;
            if (!in_array($key, self::SURVEY_THEME_KEYS, true)) {
                throw ApiException::validation('问卷样式包含未知字段', ['settings.theme' => ['未知字段：' . $key]]);
            }
            if ($key === 'logo_attachment_id') {
                $normalized[$key] = max(0, (int) $value);
                continue;
            }
            $text = is_scalar($value) || $value === null ? trim((string) $value) : '';
            if ($text === '') {
                $normalized[$key] = '';
                continue;
            }
            if ($key === 'header_text' && mb_strlen($text) > 60) {
                throw ApiException::validation('问卷样式值无效', ['settings.theme' => ['问卷头文字最多 60 个字符']]);
            }
            if (mb_strlen($text) > 128) {
                throw ApiException::validation('问卷样式值无效', ['settings.theme' => [$key . ' 不能超过 128 个字符']]);
            }
            if (in_array($key, ['color', 'background_color', 'header_background', 'text_color'], true)
                && !preg_match('/^#[0-9A-Fa-f]{6}$/', $text)) {
                throw ApiException::validation('问卷样式值无效', ['settings.theme' => [$key . ' 必须是 #RRGGBB 格式']]);
            }
            if ($key === 'font_family' && !preg_match('/^[\p{L}\p{N} ,\'\"\-\.]+$/u', $text)) {
                throw ApiException::validation('问卷样式值无效', ['settings.theme' => ['字体包含不支持的字符']]);
            }
            if ($key === 'font_size' && !preg_match('/^\d{1,3}(px|rem|em)$/', $text)) {
                throw ApiException::validation('问卷样式值无效', ['settings.theme' => ['字体大小必须是数字加 px/rem/em']]);
            }
            if ($key === 'letter_spacing' && !preg_match('/^-?\d{1,3}(px|rem|em)?$/', $text)) {
                throw ApiException::validation('问卷样式值无效', ['settings.theme' => ['字间距格式无效']]);
            }
            if ($key === 'text_align' && !in_array($text, ['left', 'center', 'right', 'justify'], true)) {
                throw ApiException::validation('问卷样式值无效', ['settings.theme' => ['对齐方式无效']]);
            }
            $normalized[$key] = $text;
        }

        return $normalized;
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
