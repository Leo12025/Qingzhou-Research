<?php
// 应用公共文件

if (!function_exists('setting')) {
    /**
     * 统一读取安装期配置。
     *
     * 优先级：runtime/settings.php > runtime/installed.php > 显式默认值。
     */
    function setting(string $key, mixed $default = ''): mixed
    {
        static $settings = null;

        if ($settings === null) {
            $settings = [];

            $legacyFile = runtime_path() . 'installed.php';
            if (is_file($legacyFile)) {
                $legacy = require $legacyFile;
                if (is_array($legacy)) {
                    $settings = $legacy;
                }
            }

            $settingsFile = runtime_path() . 'settings.php';
            if (is_file($settingsFile)) {
                $values = require $settingsFile;
                if (is_array($values)) {
                    $settings = array_merge($settings, $values);
                }
            }
        }

        if (array_key_exists($key, $settings)) {
            return $settings[$key];
        }

        return $default;
    }
}
