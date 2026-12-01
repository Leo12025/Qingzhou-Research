<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use InvalidArgumentException;
use think\facade\Config;
use think\facade\Db;
use think\Response;
use Throwable;

class Install extends BaseController
{
    public function index(): Response
    {
        if ($this->isInstalled()) {
            return Response::create('Not Found', 'html', 404);
        }

        $file = public_path() . 'static/install/index.html';
        if (is_file($file)) {
            return Response::create((string) file_get_contents($file), 'html', 200)
                ->header(['Cache-Control' => 'no-cache']);
        }

        return Response::create('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>安装向导</title></head><body><h1>安装页面缺失</h1></body></html>', 'html', 200);
    }

    public function check(): Response
    {
        if ($this->isInstalled()) {
            return $this->json(['ok' => false, 'message' => '系统已安装'], 404);
        }

        return $this->json([
            'ok' => true,
            'checks' => $this->environmentChecks(),
        ]);
    }

    public function run(): Response
    {
        if ($this->isInstalled()) {
            return $this->json(['ok' => false, 'message' => '系统已安装'], 404);
        }

        try {
            $payload = $this->request->param();
            $dbConfig = $this->validateDatabaseConfig($payload);
            $admin = $this->validateAdminConfig($payload);
            $logs = [];

            $this->writeSettings($dbConfig, $admin['username']);
            $logs[] = '应用配置已写入 runtime/settings.php';

            $this->applyDatabaseConfig($dbConfig);
            Db::query('SELECT 1');
            $logs[] = '数据库连接成功';

            $migrationOutput = (string) $this->app->console->call('migrate:run')->fetch();
            $logs[] = '数据库迁移已完成';

            $this->createAdministrator($admin);
            $logs[] = '首个平台管理员已创建';

            $this->writeLock();
            $logs[] = '安装锁定文件已写入';

            return $this->json([
                'ok' => true,
                'message' => '安装完成',
                'logs' => $logs,
                'migration_output' => trim($migrationOutput),
            ]);
        } catch (InvalidArgumentException $exception) {
            return $this->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'message' => '安装失败：' . $exception->getMessage()], 500);
        }
    }

    private function isInstalled(): bool
    {
        return is_file(runtime_path() . 'install.lock');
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
        $uploadsPath = public_path('uploads');
        $writable = [
            [
                'name' => 'runtime 目录可写',
                'ok' => is_writable(runtime_path()),
                'detail' => runtime_path(),
            ],
            [
                'name' => 'runtime/settings.php 可写',
                'ok' => is_file($settingsPath) ? is_writable($settingsPath) : is_writable(runtime_path()),
                'detail' => $settingsPath,
            ],
            [
                'name' => 'public/uploads 可写',
                'ok' => (is_dir($uploadsPath) ? is_writable($uploadsPath) : is_writable(public_path())),
                'detail' => $uploadsPath,
            ],
        ];

        foreach ($writable as $check) {
            $checks[] = $check;
        }

        return $checks;
    }

    private function validateDatabaseConfig(array $payload): array
    {
        $host = trim((string) ($payload['db_host'] ?? ''));
        $port = (int) ($payload['db_port'] ?? 3306);
        $database = trim((string) ($payload['db_name'] ?? ''));
        $username = trim((string) ($payload['db_user'] ?? ''));
        $password = (string) ($payload['db_pass'] ?? '');
        $prefix = trim((string) ($payload['db_prefix'] ?? ''));
        $charset = trim((string) ($payload['db_charset'] ?? 'utf8mb4'));

        if ($host === '' || $database === '' || $username === '') {
            throw new InvalidArgumentException('请填写数据库地址、库名和用户名');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('数据库端口无效');
        }
        if (!in_array($charset, ['utf8mb4', 'utf8', 'gbk'], true)) {
            throw new InvalidArgumentException('数据库字符集不受支持');
        }
        if ($prefix !== '' && preg_match('/^[A-Za-z0-9_]+$/', $prefix) !== 1) {
            throw new InvalidArgumentException('表前缀只能包含字母、数字和下划线');
        }

        return [
            'DB_DRIVER' => 'mysql',
            'DB_TYPE' => 'mysql',
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
            'DB_NAME' => $database,
            'DB_USER' => $username,
            'DB_PASS' => $password,
            'DB_PREFIX' => $prefix,
            'DB_CHARSET' => $charset,
        ];
    }

    private function validateAdminConfig(array $payload): array
    {
        $username = trim((string) ($payload['admin_username'] ?? ''));
        $password = (string) ($payload['admin_password'] ?? '');
        $realName = trim((string) ($payload['admin_real_name'] ?? ''));

        if (preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username) !== 1) {
            throw new InvalidArgumentException('管理员用户名需为 3-64 位字母、数字、点、下划线或短横线');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('管理员密码至少 8 位');
        }

        return [
            'username' => $username,
            'password' => $password,
            'real_name' => $realName !== '' ? mb_substr($realName, 0, 64) : null,
        ];
    }

    private function writeSettings(array $dbConfig, string $username): void
    {
        $settings = array_merge($dbConfig, [
            'APP_DEBUG' => false,
            'APP_ENV' => 'production',
            'DEFAULT_LANG' => 'zh-cn',
            'JWT_SECRET' => bin2hex(random_bytes(32)),
            'JWT_ALG' => 'HS256',
            'JWT_TTL' => 7200,
            'APP_KEY' => bin2hex(random_bytes(32)),
            'PLATFORM_ADMIN_USERNAMES' => $username,
        ]);

        $file = runtime_path() . 'settings.php';
        $content = "<?php\n\nreturn " . var_export($settings, true) . ";\n";
        if (file_put_contents($file, $content, LOCK_EX) === false) {
            throw new InvalidArgumentException('无法写入 runtime/settings.php');
        }
        chmod($file, 0600);
    }

    private function applyDatabaseConfig(array $dbConfig): void
    {
        $database = Config::get('database', []);
        $database['default'] = 'mysql';
        $database['connections']['mysql'] = [
            'type' => 'mysql',
            'hostname' => $dbConfig['DB_HOST'],
            'database' => $dbConfig['DB_NAME'],
            'username' => $dbConfig['DB_USER'],
            'password' => $dbConfig['DB_PASS'],
            'hostport' => $dbConfig['DB_PORT'],
            'charset' => $dbConfig['DB_CHARSET'],
            'prefix' => $dbConfig['DB_PREFIX'],
            'deploy' => 0,
            'rw_separate' => false,
            'master_num' => 1,
            'slave_no' => '',
            'fields_strict' => true,
            'break_reconnect' => false,
            'trigger_sql' => false,
            'fields_cache' => false,
        ];
        Config::set($database, 'database');
    }

    private function createAdministrator(array $admin): void
    {
        if (Db::table('users')->where('username', $admin['username'])->find() !== null) {
            throw new InvalidArgumentException('管理员用户名已存在');
        }

        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            $userId = (int) Db::table('users')->insertGetId([
                'username' => $admin['username'],
                'real_name' => $admin['real_name'],
                'password_hash' => password_hash($admin['password'], PASSWORD_BCRYPT, ['cost' => 12]),
                'status' => 1,
                'is_platform_admin' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $teamId = (int) Db::table('teams')->insertGetId([
                'name' => $admin['username'] . '的团队',
                'owner_id' => $userId,
                'advanced_enabled' => 0,
                'wecom_enabled' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Db::table('team_members')->insert([
                'team_id' => $teamId,
                'user_id' => $userId,
                'role' => 'owner',
                'created_at' => $now,
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }
    }

    private function writeLock(): void
    {
        $content = (string) json_encode([
            'installed_at' => date(DATE_ATOM),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (file_put_contents(runtime_path() . 'install.lock', $content, LOCK_EX) === false) {
            throw new InvalidArgumentException('无法写入安装锁定文件');
        }
    }
}
