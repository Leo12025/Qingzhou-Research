<?php

use think\migration\Migrator;

class CreateIdentityTables extends Migrator
{
    public function up()
    {
        $this->table('users', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '用户表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('username', 'string', ['limit' => 64, 'null' => false, 'comment' => '用户名'])
            ->addColumn('email', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('phone', 'string', ['limit' => 32, 'null' => true])
            ->addColumn('real_name', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('password_hash', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('status', 'boolean', ['default' => 1, 'null' => false, 'comment' => '1正常 0禁用'])
            ->addColumn('last_login_at', 'timestamp', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['username'], ['unique' => true, 'name' => 'uk_username'])
            ->addIndex(['email'], ['unique' => true, 'name' => 'uk_email'])
            ->addIndex(['phone'], ['unique' => true, 'name' => 'uk_phone'])
            ->create();

        $this->table('teams', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '团队表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('owner_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->create();

        $this->table('team_members', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '团队成员表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('role', 'string', ['limit' => 20, 'null' => false, 'default' => 'viewer', 'comment' => 'owner/editor/analyst/viewer'])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['team_id', 'user_id'], ['unique' => true, 'name' => 'uk_team_user'])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('team_members');
        $this->dropTable('teams');
        $this->dropTable('users');
    }
}
