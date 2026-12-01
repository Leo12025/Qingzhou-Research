<?php

use think\facade\Db;
use think\migration\Migrator;

class NormalizeRegistrationModes extends Migrator
{
    public function up()
    {
        $now = date('Y-m-d H:i:s');

        Db::table('platform_settings')
            ->where('config_key', 'registration_mode')
            ->whereIn('value_json', ['"invite"', '"link"'])
            ->update(['value_json' => '"closed"', 'updated_at' => $now]);

        Db::table('registration_tokens')
            ->where('kind', 'link')
            ->update(['kind' => 'invite', 'updated_at' => $now]);
    }

    public function down()
    {
        // 历史注册模式不可逆，保留归一化结果。
    }
}
