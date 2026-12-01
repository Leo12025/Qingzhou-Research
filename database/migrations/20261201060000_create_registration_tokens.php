<?php

use think\migration\Migrator;

class CreateRegistrationTokens extends Migrator
{
    public function up()
    {
        $this->table('registration_tokens', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '注册邀请码与指定链接令牌表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('token', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('kind', 'string', ['limit' => 16, 'null' => false, 'default' => 'invite', 'comment' => 'invite/link'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'active', 'comment' => 'active/disabled'])
            ->addColumn('max_uses', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('used_count', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('expires_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addColumn('note', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_by', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('updated_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)', 'update' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['token'], ['unique' => true, 'name' => 'uk_token'])
            ->addIndex(['kind', 'status'], ['name' => 'idx_kind_status'])
            ->addIndex(['team_id', 'created_at'], ['name' => 'idx_team_time'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('registration_tokens');
    }
}
