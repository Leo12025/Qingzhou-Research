<?php
declare (strict_types = 1);

namespace app;

use think\Service;

/**
 * 应用服务类
 */
class AppService extends Service
{
    public function register()
    {
        // 服务注册
    }

    public function boot()
    {
        $environment = strtolower(trim((string) setting('APP_ENV', '')));
        if (!in_array($environment, ['production', 'prod'], true)) {
            return;
        }

        if (filter_var(setting('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN)) {
            throw new \RuntimeException('生产环境必须关闭 APP_DEBUG');
        }

        foreach (['JWT_SECRET', 'APP_KEY'] as $name) {
            $value = trim((string) setting($name, ''));
            if (strlen($value) < 32
                || preg_match('/(replace-with|changeme|example|local-dev|0123456789abcdef)/i', $value) === 1) {
                throw new \RuntimeException($name . ' 仍为弱密钥或占位值，请先轮换');
            }
        }
    }
}
