<?php

use think\migration\Migrator;

class CreateChannelInvitationTables extends Migrator
{
    public function up()
    {
        $this->table('channels', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '发布渠道表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('code', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('type', 'string', ['limit' => 20, 'null' => false, 'default' => 'link'])
            ->addColumn('extra_json', 'json', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'code'], ['unique' => true, 'name' => 'uk_survey_code'])
            ->create();

        $this->table('invitations', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '邀请记录表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('channel_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('target_type', 'string', ['limit' => 16, 'null' => false])
            ->addColumn('target', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('token', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending'])
            ->addColumn('sent_at', 'timestamp', ['null' => true])
            ->addColumn('opened_at', 'timestamp', ['null' => true])
            ->addColumn('completed_at', 'timestamp', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['token'], ['unique' => true, 'name' => 'uk_token'])
            ->addIndex(['survey_id', 'status'], ['name' => 'idx_survey_status'])
            ->addIndex(['target_type', 'target'], ['name' => 'idx_target'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('invitations');
        $this->dropTable('channels');
    }
}
