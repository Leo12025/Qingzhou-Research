<?php

use think\migration\Migrator;

class CreateGovernanceTrustTables extends Migrator
{
    public function up()
    {
        $this->table('approval_records', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '发布审批记录表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('target_version_no', 'integer', ['null' => false, 'comment' => '申请发布的目标版本'])
            ->addColumn('applicant_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('approver_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending', 'comment' => 'pending/approved/rejected/withdrawn'])
            ->addColumn('comment', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('submitted_at', 'datetime', ['limit' => 3, 'null' => false])
            ->addColumn('decided_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['survey_id', 'status'], ['name' => 'idx_survey_status'])
            ->addIndex(['approver_id', 'status'], ['name' => 'idx_approver'])
            ->create();

        $this->table('wecom_messages', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '企微消息任务表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('invitation_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('department_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => true, 'comment' => '平台用户，企微 UserID 通过 user_identities 解析'])
            ->addColumn('msg_type', 'string', ['limit' => 32, 'null' => false, 'comment' => 'invite/remind/result'])
            ->addColumn('template_code', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('content_json', 'json', ['null' => false])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending', 'comment' => 'pending/sent/failed'])
            ->addColumn('attempts', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('error_msg', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('sent_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['survey_id', 'status'], ['name' => 'idx_survey_status'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->create();

        $this->table('webhook_endpoints', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => 'Webhook 端点表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('url', 'string', ['limit' => 500, 'null' => false])
            ->addColumn('secret_encrypted', 'text', ['null' => false])
            ->addColumn('key_version', 'tinyinteger', ['null' => false, 'default' => 1, 'comment' => '加密密钥版本'])
            ->addColumn('events_json', 'json', ['null' => false, 'comment' => '订阅的事件列表'])
            ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('updated_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)', 'update' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['team_id', 'status'], ['name' => 'idx_team_status'])
            ->create();

        $this->table('webhook_deliveries', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => 'Webhook 投递日志表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('endpoint_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('event', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('event_id', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('payload_json', 'json', ['null' => false])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending', 'comment' => 'pending/success/failed'])
            ->addColumn('attempts', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('response_code', 'integer', ['null' => true])
            ->addColumn('error_msg', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('delivered_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addIndex(['endpoint_id', 'event_id'], ['unique' => true, 'name' => 'uk_endpoint_event'])
            ->addIndex(['endpoint_id', 'status'], ['name' => 'idx_endpoint_status'])
            ->create();

        $this->table('attachment_links', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '富文本附件引用表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('owner_type', 'string', ['limit' => 32, 'null' => false, 'comment' => 'question/option/survey/success_page/answer'])
            ->addColumn('owner_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('attachment_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('position', 'integer', ['null' => false, 'default' => 0, 'comment' => '在富文本中的出现顺序'])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['owner_type', 'owner_id', 'attachment_id'], ['unique' => true, 'name' => 'uk_owner_attachment'])
            ->addIndex(['attachment_id'], ['name' => 'idx_attachment'])
            ->create();

        $this->table('trust_chain_blocks', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '可信链区块表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('block_index', 'integer', ['null' => false])
            ->addColumn('block_type', 'string', ['limit' => 16, 'null' => false, 'comment' => 'genesis/answer/root'])
            ->addColumn('ref_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'version_id 或 record_id，root 为 0'])
            ->addColumn('prev_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('payload_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('block_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('nonce', 'biginteger', ['null' => false, 'default' => 0])
            ->addColumn('payload_json', 'json', ['null' => false, 'comment' => '参与哈希的规范化子集，不含答案明文'])
            ->addColumn('occurred_at', 'datetime', ['limit' => 3, 'null' => false])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['survey_id', 'block_index'], ['unique' => true, 'name' => 'uk_survey_index'])
            ->addIndex(['ref_id'], ['name' => 'idx_ref'])
            ->addIndex(['survey_id', 'occurred_at'], ['name' => 'idx_survey_time'])
            ->create();

        $this->table('trust_chain_roots', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '可信链根哈希存证表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('root_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('block_index', 'integer', ['null' => false, 'comment' => '存证时的最后一块序号'])
            ->addColumn('anchor_type', 'string', ['limit' => 32, 'null' => false, 'comment' => 'object_storage/email/worm/chain'])
            ->addColumn('anchor_ref', 'string', ['limit' => 500, 'null' => true, 'comment' => '对象存储版本 ID / 邮件 ID / 链上交易哈希'])
            ->addColumn('anchored_at', 'datetime', ['limit' => 3, 'null' => false])
            ->addIndex(['survey_id', 'root_hash'], ['unique' => true, 'name' => 'uk_survey_root'])
            ->addIndex(['survey_id', 'anchored_at'], ['name' => 'idx_survey_time'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('trust_chain_roots');
        $this->dropTable('trust_chain_blocks');
        $this->dropTable('attachment_links');
        $this->dropTable('webhook_deliveries');
        $this->dropTable('webhook_endpoints');
        $this->dropTable('wecom_messages');
        $this->dropTable('approval_records');
    }
}
