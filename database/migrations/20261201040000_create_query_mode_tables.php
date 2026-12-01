<?php

declare(strict_types=1);

use think\migration\Migrator;

class CreateQueryModeTables extends Migrator
{
    public function up(): void
    {
        $this->table('query_records', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '查询模式数据源行',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('channel_code', 'string', ['limit' => 64, 'null' => true, 'default' => null])
            ->addColumn('row_no', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('data_json', 'text', ['null' => false, 'comment' => '行数据 JSON'])
            ->addColumn('search_text', 'text', ['null' => true, 'comment' => '关键字检索文本'])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['survey_id', 'channel_code', 'row_no'], ['name' => 'idx_query_survey_channel'])
            ->addIndex(['team_id', 'survey_id'], ['name' => 'idx_query_team'])
            ->create();

        $this->execute('ALTER TABLE `query_records` MODIFY `data_json` LONGTEXT NOT NULL');
        $this->execute('ALTER TABLE `query_records` MODIFY `search_text` TEXT NULL');
    }

    public function down(): void
    {
        $this->dropTable('query_records');
    }
}
