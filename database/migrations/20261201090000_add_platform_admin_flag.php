<?php

use think\migration\Migrator;

class AddPlatformAdminFlag extends Migrator
{
    public function up()
    {
        $table = $this->table('users');
        if (!$table->hasColumn('is_platform_admin')) {
            $table->addColumn('is_platform_admin', 'boolean', [
                'default' => 0,
                'null' => false,
                'comment' => '平台管理员标识，仅由租户中心维护',
            ])->update();
        }

        $names = preg_split('/[\s,;]+/', strtolower(trim((string) setting('PLATFORM_ADMIN_USERNAMES', ''))) ?: '');
        $names = array_values(array_filter(array_map(
            static fn ($name) => strtolower(trim((string) $name)),
            $names ?: []
        )));
        if ($names === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $this->execute(
            'UPDATE users SET is_platform_admin = 1 WHERE LOWER(username) IN (' . $placeholders . ')',
            $names
        );
    }

    public function down()
    {
        $table = $this->table('users');
        if ($table->hasColumn('is_platform_admin')) {
            $table->removeColumn('is_platform_admin')->update();
        }
    }
}
