<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\AccessService;
use app\service\JwtService;
use think\facade\Db;
use think\Response;
use Throwable;

class Upgrade extends BaseController
{
    public function index(): Response
    {
        if (!$this->isInstalled()) {
            return Response::create('Not Found', 'html', 404);
        }

        $file = public_path() . 'static/upgrade/index.html';
        if (is_file($file)) {
            return Response::create((string) file_get_contents($file), 'html', 200)
                ->header(['Cache-Control' => 'no-cache']);
        }

        return Response::create('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>升级向导</title></head><body><h1>升级页面缺失</h1></body></html>', 'html', 200);
    }

    public function check(): Response
    {
        if (!$this->isInstalled()) {
            return $this->json(['ok' => false, 'message' => '系统尚未安装，请先完成安装'], 404);
        }
        if ($this->platformAdminId() === 0) {
            return $this->json(['ok' => false, 'message' => '请先登录平台管理员账号'], 401);
        }

        return $this->json([
            'ok' => true,
            'checks' => $this->environmentChecks(),
        ]);
    }

    public function run(): Response
    {
        if (!$this->isInstalled()) {
            return $this->json(['ok' => false, 'message' => '系统尚未安装，请先完成安装'], 404);
        }
        if ($this->platformAdminId() === 0) {
            return $this->json(['ok' => false, 'message' => '请先登录平台管理员账号'], 401);
        }

        $settingsPath = runtime_path() . 'settings.php';
        if (!is_file($settingsPath) || !is_readable($settingsPath)) {
            return $this->json(['ok' => false, 'message' => 'runtime/settings.php 不存在或不可读，无法升级'], 422);
        }

        $lock = $this->acquireLock();
        if ($lock === false) {
            return $this->json(['ok' => false, 'message' => '另有升级任务正在执行，请稍后重试'], 409);
        }

        try {
            Db::query('SELECT 1');
            $logs = ['数据库连接成功'];

            $migrationOutput = (string) $this->app->console->call('migrate:run')->fetch();
            $logs[] = '数据库迁移已完成';

            $statusOutput = (string) $this->app->console->call('migrate:status')->fetch();

            return $this->json([
                'ok' => true,
                'message' => '升级完成',
                'logs' => $logs,
                'migration_output' => trim($migrationOutput),
                'status_output' => trim($statusOutput),
            ]);
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'message' => '升级失败：' . $exception->getMessage()], 500);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function isInstalled(): bool
    {
        return is_file(runtime_path() . 'install.lock');
    }

    private function platformAdminId(): int
    {
        $authorization = trim((string) $this->request->header('Authorization', ''));
        if (str_starts_with($authorization, 'Bearer ')) {
            $token = trim(substr($authorization, 7));
        } else {
            $token = trim((string) $this->request->cookie('wj_admin_token', ''));
        }
        if ($token === '') {
            return 0;
        }

        try {
            $claims = JwtService::parse(
                $token,
                (string) setting('JWT_SECRET', 'change-me'),
                (string) setting('JWT_ALG', 'HS256')
            );
        } catch (Throwable) {
            return 0;
        }

        $userId = (int) ($claims['sub'] ?? 0);
        if ($userId <= 0 || !AccessService::userIsActive($userId) || !AccessService::isPlatformAdmin($userId)) {
            return 0;
        }

        return $userId;
    }

    private function acquireLock()
    {
        $handle = @fopen(runtime_path() . 'upgrade.lock', 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }

        return $handle;
    }

    private function json(array $data, int $status = 200): Response
    {
        return Response::create($data, 'json', $status)->header([
            'Cache-Control' => 'no-store',
        ]);
    }

    private function environmentChecks(): array
    {
        $extensions = ['pdo_mysql', 'mbstring', 'json', 'fileinfo', 'zip', 'openssl'];
        $checks = [
            [
                'name' => 'PHP 8.1+',
                'ok' => PHP_VERSION_ID >= 80100,
                'detail' => PHP_VERSION,
            ],
        ];

        foreach ($extensions as $extension) {
            $checks[] = [
                'name' => '扩展 ' . $extension,
                'ok' => extension_loaded($extension),
                'detail' => extension_loaded($extension) ? '已启用' : '未启用',
            ];
        }

        $settingsPath = runtime_path() . 'settings.php';
        $checks[] = [
            'name' => 'runtime/settings.php 存在且可读',
            'ok' => is_file($settingsPath) && is_readable($settingsPath),
            'detail' => $settingsPath,
        ];
        $checks[] = [
            'name' => 'runtime 目录可写',
            'ok' => is_writable(runtime_path()),
            'detail' => runtime_path(),
        ];

        try {
            Db::query('SELECT 1');
            $databaseOk = true;
            $databaseDetail = '连接成功';
        } catch (Throwable $exception) {
            $databaseOk = false;
            $databaseDetail = $exception->getMessage();
        }
        $checks[] = [
            'name' => '数据库连接',
            'ok' => $databaseOk,
            'detail' => $databaseDetail,
        ];

        return $checks;
    }
}
