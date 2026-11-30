<?php

use think\migration\Migrator;

class CreateStatsAuxTables extends Migrator
{
    public function up()
    {
        $this->table('survey_stats', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '统计聚合表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('question_code', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('option_code', 'string', ['limit' => 64, 'null' => false, 'default' => '0'])
            ->addColumn('dimension_key', 'string', ['limit' => 64, 'null' => false, 'default' => 'all'])
            ->addColumn('dimension_value', 'string', ['limit' => 128, 'null' => false, 'default' => 'all'])
            ->addColumn('cnt', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'question_code', 'option_code', 'dimension_key', 'dimension_value'], ['unique' => true, 'name' => 'uk_stat'])
            ->create();

        $this->table('survey_daily_stats', [
            'id' => false,
            'primary_key' => ['survey_id', 'stat_date'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '每日统计表',
        ])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('stat_date', 'date', ['null' => false])
            ->addColumn('views', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('starts', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('submits', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('valid_submits', 'integer', ['null' => false, 'default' => 0])
            ->create();

        $this->table('attachments', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '附件表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('owner_type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('owner_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('disk', 'string', ['limit' => 32, 'null' => false, 'default' => 'local'])
            ->addColumn('path', 'string', ['limit' => 500, 'null' => false])
            ->addColumn('original_name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('mime_type', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('size', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('sha256', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['owner_type', 'owner_id'], ['name' => 'idx_owner'])
            ->create();

        $this->table('templates', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '模板表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('category', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('type', 'string', ['limit' => 20, 'null' => false, 'default' => 'survey'])
            ->addColumn('content_json', 'text', ['null' => false])
            ->addColumn('is_public', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('created_by', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->create();
        $this->execute('ALTER TABLE `templates` MODIFY `content_json` LONGTEXT NOT NULL');

        $this->table('operation_logs', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '操作日志表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('action', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('target', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('detail_json', 'json', ['null' => true])
            ->addColumn('ip', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'created_at'], ['name' => 'idx_survey_time'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->create();

        $this->table('api_tokens', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '开放 API Token 表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('token_hash', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('scopes_json', 'json', ['null' => true])
            ->addColumn('expired_at', 'timestamp', ['null' => true])
            ->addColumn('last_used_at', 'timestamp', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['token_hash'], ['unique' => true, 'name' => 'uk_token_hash'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('api_tokens');
        $this->dropTable('operation_logs');
        $this->dropTable('templates');
        $this->dropTable('attachments');
        $this->dropTable('survey_daily_stats');
        $this->dropTable('survey_stats');
    }
}
