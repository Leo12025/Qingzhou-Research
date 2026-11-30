<?php

use think\migration\Migrator;

class CreateAnswerTables extends Migrator
{
    public function up()
    {
        $this->table('answer_sessions', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '答题会话表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('version_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('channel_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('invitation_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('respondent_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('token', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('ip', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('user_agent', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('device_fingerprint', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'in_progress'])
            ->addColumn('started_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('expires_at', 'timestamp', ['null' => true])
            ->addIndex(['token'], ['unique' => true, 'name' => 'uk_token'])
            ->addIndex(['survey_id', 'status', 'updated_at'], ['name' => 'idx_survey_status'])
            ->addIndex(['ip', 'started_at'], ['name' => 'idx_ip_time'])
            ->create();

        $this->table('answer_records', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '答卷记录表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('version_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('channel_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('invitation_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('respondent_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('ip', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('region_json', 'json', ['null' => true])
            ->addColumn('duration_sec', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'valid'])
            ->addColumn('invalid_reason', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('idempotency_key', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('submitted_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'submitted_at'], ['name' => 'idx_survey_submitted'])
            ->addIndex(['survey_id', 'channel_id'], ['name' => 'idx_survey_channel'])
            ->addIndex(['session_id'], ['unique' => true, 'name' => 'uk_session'])
            ->addIndex(['idempotency_key'], ['unique' => true, 'name' => 'uk_idempotency'])
            ->create();

        $this->table('answers', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '逐题答案表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('record_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '分片键'])
            ->addColumn('question_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('question_code', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('question_type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('answer_text', 'text', ['null' => true, 'comment' => '非敏感明文/富文本纯文本'])
            ->addColumn('answer_json', 'json', ['null' => true, 'comment' => '答案结构，敏感题不含明文'])
            ->addColumn('answer_cipher', 'text', ['null' => true, 'comment' => 'AES-256 加密的敏感答案明文'])
            ->addColumn('key_version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('masked_text', 'string', ['limit' => 128, 'null' => true, 'comment' => '前6后4固定4星号'])
            ->addColumn('is_sensitive', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('score', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['record_id'], ['name' => 'idx_record'])
            ->addIndex(['survey_id', 'question_id'], ['name' => 'idx_survey_question'])
            ->create();

        $this->table('answer_options', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '选项级答案表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('answer_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '分片键，与 answers 同片'])
            ->addColumn('question_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('option_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('row_code', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->addIndex(['answer_id'], ['name' => 'idx_answer'])
            ->addIndex(['question_id', 'option_id'], ['name' => 'idx_question_option'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('answer_options');
        $this->dropTable('answers');
        $this->dropTable('answer_records');
        $this->dropTable('answer_sessions');
    }
}
