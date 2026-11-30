<?php

use think\migration\Migrator;

class CreateSurveyTables extends Migrator
{
    public function up()
    {
        $this->table('surveys', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '问卷主表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('creator_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('type', 'string', ['limit' => 20, 'null' => false, 'default' => 'survey', 'comment' => 'survey/form/exam/vote'])
            ->addColumn('status', 'string', ['limit' => 20, 'null' => false, 'default' => 'draft', 'comment' => 'draft/pending/collecting/paused/closed/archived/deleted'])
            ->addColumn('share_hash', 'string', ['limit' => 16, 'null' => false, 'comment' => '根路径短链 /s/{hash}'])
            ->addColumn('current_version_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('draft_version_no', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('response_count', 'integer', ['null' => false, 'default' => 0, 'comment' => '由统计队列回写，口径=valid 答卷数'])
            ->addColumn('published_at', 'timestamp', ['null' => true])
            ->addColumn('closed_at', 'timestamp', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('deleted_at', 'timestamp', ['null' => true])
            ->addIndex(['share_hash'], ['unique' => true, 'name' => 'uk_share_hash'])
            ->addIndex(['team_id', 'status', 'deleted_at'], ['name' => 'idx_team_status'])
            ->addIndex(['creator_id'], ['name' => 'idx_creator'])
            ->create();

        $this->table('survey_versions', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '问卷版本快照表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('version_no', 'integer', ['null' => false])
            ->addColumn('snapshot_json', 'text', ['null' => false, 'comment' => '完整问卷定义快照'])
            ->addColumn('change_log', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('is_published', 'boolean', ['null' => false, 'default' => 1])
            ->addColumn('created_by', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'version_no'], ['unique' => true, 'name' => 'uk_survey_version'])
            ->create();
        $this->execute('ALTER TABLE `survey_versions` MODIFY `snapshot_json` LONGTEXT NOT NULL');

        $this->table('question_groups', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '题目分组表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->addIndex(['survey_id', 'sort_order'], ['unique' => true, 'name' => 'uk_survey_sort'])
            ->create();

        $this->table('questions', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '题目表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('group_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('title', 'text', ['null' => false])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('is_required', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('settings_json', 'json', ['null' => true])
            ->addColumn('deleted_at', 'timestamp', ['null' => true])
            ->addIndex(['survey_id', 'sort_order'], ['name' => 'idx_survey_sort'])
            ->create();

        $this->table('options', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '题目选项表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('question_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('code', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('label', 'text', ['null' => false])
            ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('is_exclusive', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('is_other', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('score', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => true])
            ->addColumn('image_url', 'string', ['limit' => 500, 'null' => true])
            ->addIndex(['question_id', 'sort_order'], ['name' => 'idx_question_sort'])
            ->create();

        $this->table('logic_rules', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '问卷逻辑规则表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('priority', 'integer', ['null' => false, 'default' => 100])
            ->addColumn('conditions_json', 'json', ['null' => false])
            ->addColumn('actions_json', 'json', ['null' => false])
            ->addColumn('enabled', 'boolean', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'priority'], ['name' => 'idx_survey_priority'])
            ->create();

        $this->table('survey_settings', [
            'id' => false,
            'primary_key' => ['survey_id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '问卷设置表',
        ])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('start_at', 'timestamp', ['null' => true])
            ->addColumn('end_at', 'timestamp', ['null' => true])
            ->addColumn('access_type', 'string', ['limit' => 20, 'null' => false, 'default' => 'public'])
            ->addColumn('access_password', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('captcha_enabled', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('max_responses', 'integer', ['null' => true])
            ->addColumn('per_ip_limit', 'integer', ['null' => true])
            ->addColumn('per_device_limit', 'integer', ['null' => true])
            ->addColumn('per_user_limit', 'integer', ['null' => true])
            ->addColumn('show_progress', 'boolean', ['null' => false, 'default' => 1])
            ->addColumn('allow_save_draft', 'boolean', ['null' => false, 'default' => 1])
            ->addColumn('collect_ip', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('allow_full_export', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('success_text', 'text', ['null' => true])
            ->addColumn('redirect_url', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('theme_json', 'json', ['null' => true])
            ->create();
    }

    public function down()
    {
        $this->dropTable('survey_settings');
        $this->dropTable('logic_rules');
        $this->dropTable('options');
        $this->dropTable('questions');
        $this->dropTable('question_groups');
        $this->dropTable('survey_versions');
        $this->dropTable('surveys');
    }
}
