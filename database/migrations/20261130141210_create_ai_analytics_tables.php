<?php

use think\migration\Migrator;

class CreateAiAnalyticsTables extends Migrator
{
    public function up()
    {
        $this->table('ai_providers', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => 'AI 供应商配置表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('driver', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('model', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('base_url', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('api_key_encrypted', 'text', ['null' => false])
            ->addColumn('key_version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('timeout_ms', 'integer', ['null' => false, 'default' => 30000])
            ->addColumn('quota_json', 'json', ['null' => true])
            ->addColumn('is_default', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('status', 'boolean', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['team_id', 'status'], ['name' => 'idx_team_status'])
            ->create();

        $this->table('ai_prompt_templates', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => 'Prompt 模板表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => true, 'comment' => 'NULL 表示系统内置'])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('system_prompt', 'text', ['null' => false])
            ->addColumn('user_prompt_template', 'text', ['null' => false])
            ->addColumn('variables_json', 'json', ['null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('is_active', 'boolean', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['team_id', 'type', 'is_active'], ['name' => 'idx_team_type'])
            ->create();

        $this->table('ai_tasks', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => 'AI 任务表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('provider_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('template_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('input_json', 'json', ['null' => false])
            ->addColumn('output_json', 'text', ['null' => true])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending'])
            ->addColumn('tokens_in', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('tokens_out', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('cost', 'decimal', ['precision' => 12, 'scale' => 4, 'null' => false, 'default' => 0])
            ->addColumn('latency_ms', 'integer', ['null' => true])
            ->addColumn('error_msg', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('idempotency_key', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('finished_at', 'timestamp', ['null' => true])
            ->addIndex(['team_id', 'type', 'created_at'], ['name' => 'idx_team_type_time'])
            ->addIndex(['survey_id', 'created_at'], ['name' => 'idx_survey'])
            ->addIndex(['team_id', 'idempotency_key'], ['unique' => true, 'name' => 'uk_idempotency'])
            ->create();

        $this->table('user_profiles', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '用户画像表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('external_id', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('login_user_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('device_id', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('email', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('phone', 'string', ['limit' => 32, 'null' => true])
            ->addColumn('attributes_json', 'json', ['null' => true])
            ->addColumn('tags_json', 'json', ['null' => true])
            ->addColumn('last_active_at', 'timestamp', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['team_id', 'external_id'], ['unique' => true, 'name' => 'uk_team_external'])
            ->addIndex(['team_id', 'login_user_id'], ['name' => 'idx_team_login'])
            ->addIndex(['team_id', 'device_id'], ['name' => 'idx_team_device'])
            ->create();

        $this->table('user_events', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '行为事件表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('profile_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('event_id', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('event_name', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('properties_json', 'json', ['null' => true])
            ->addColumn('event_time', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('received_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['team_id', 'event_id'], ['unique' => true, 'name' => 'uk_team_event'])
            ->addIndex(['profile_id', 'event_time'], ['name' => 'idx_profile_time'])
            ->addIndex(['survey_id', 'event_name', 'event_time'], ['name' => 'idx_survey_event'])
            ->create();

        $this->table('segments', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '用户分群表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('type', 'string', ['limit' => 16, 'null' => false, 'default' => 'dynamic'])
            ->addColumn('rules_json', 'json', ['null' => true])
            ->addColumn('member_count', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('created_by', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['team_id', 'type'], ['name' => 'idx_team'])
            ->create();

        $this->table('segment_members', [
            'id' => false,
            'primary_key' => ['segment_id', 'profile_id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '分群成员表',
        ])
            ->addColumn('segment_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('profile_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('joined_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['profile_id'], ['name' => 'idx_profile'])
            ->create();

        $this->table('analysis_reports', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '分析报告表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('task_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('content_json', 'json', ['null' => false])
            ->addColumn('created_by', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'type', 'created_at'], ['name' => 'idx_survey_type'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('analysis_reports');
        $this->dropTable('segment_members');
        $this->dropTable('segments');
        $this->dropTable('user_events');
        $this->dropTable('user_profiles');
        $this->dropTable('ai_tasks');
        $this->dropTable('ai_prompt_templates');
        $this->dropTable('ai_providers');
    }
}
