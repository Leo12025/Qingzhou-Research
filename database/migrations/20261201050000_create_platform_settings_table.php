<?php

use think\migration\Migrator;

class CreatePlatformSettingsTable extends Migrator
{
    public function up()
    {
        $this->table('platform_settings', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '平台级配置表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('scope', 'string', ['limit' => 20, 'null' => false, 'default' => 'platform'])
            ->addColumn('scope_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('config_key', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('value_json', 'json', ['null' => false])
            ->addColumn('description', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('updated_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)', 'update' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['scope', 'scope_id', 'config_key'], ['unique' => true, 'name' => 'uk_scope_key'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('platform_settings');
    }
}
