<?php

use think\migration\Migrator;

class CreateWecomIdentityTables extends Migrator
{
    public function up()
    {
        $this->table('wecom_configs', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '企业微信主体配置表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('corp_id', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('agent_id', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('secret_encrypted', 'text', ['null' => false, 'comment' => '企业微信应用 Secret，AES 加密'])
            ->addColumn('key_version', 'tinyinteger', ['null' => false, 'default' => 1, 'comment' => '加密密钥版本'])
            ->addColumn('redirect_uri', 'string', ['limit' => 255, 'null' => false, 'comment' => '需在回调域名白名单内'])
            ->addColumn('corp_name', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 1])
            ->addColumn('sync_enabled', 'tinyinteger', ['null' => false, 'default' => 0])
            ->addColumn('last_sync_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('updated_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)', 'update' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['team_id', 'corp_id'], ['unique' => true, 'name' => 'uk_team_corp'])
            ->create();

        $this->table('user_identities', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '第三方身份绑定表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('provider', 'string', ['limit' => 32, 'null' => false, 'default' => 'wecom', 'comment' => '预留钉钉/飞书等身份源'])
            ->addColumn('corp_id', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('external_userid', 'string', ['limit' => 128, 'null' => true, 'comment' => '企微外部联系人 ID'])
            ->addColumn('wechat_userid', 'string', ['limit' => 128, 'null' => false, 'comment' => '企微成员 UserID'])
            ->addColumn('unionid', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 1, 'comment' => '1绑定 0已解绑'])
            ->addColumn('bound_at', 'datetime', ['limit' => 3, 'null' => false])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('updated_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)', 'update' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['corp_id', 'wechat_userid', 'status'], ['unique' => true, 'name' => 'uk_corp_userid'])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->addIndex(['team_id', 'provider'], ['name' => 'idx_team_provider'])
            ->create();

        $this->table('org_departments', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '通讯录部门表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('corp_id', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('external_dept_id', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('parent_external_id', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('synced_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addIndex(['corp_id', 'external_dept_id'], ['unique' => true, 'name' => 'uk_corp_dept'])
            ->addIndex(['team_id'], ['name' => 'idx_team'])
            ->create();

        $this->table('org_department_members', [
            'id' => false,
            'primary_key' => ['department_id', 'user_id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '通讯录部门成员表',
        ])
            ->addColumn('department_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('source', 'string', ['limit' => 32, 'null' => false, 'default' => 'wecom'])
            ->addColumn('synced_at', 'datetime', ['limit' => 3, 'null' => false])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('org_department_members');
        $this->dropTable('org_departments');
        $this->dropTable('user_identities');
        $this->dropTable('wecom_configs');
    }
}
