<?php

declare(strict_types=1);

use think\migration\Migrator;

class CreateExportJobs extends Migrator
{
    public function up(): void
    {
        $this->table('export_jobs', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '导出任务表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('format', 'string', ['limit' => 16, 'null' => false, 'comment' => 'csv/xls/doc'])
            ->addColumn('mode', 'string', ['limit' => 16, 'null' => false, 'default' => 'masked', 'comment' => 'masked/full'])
            ->addColumn('filters_json', 'text', ['null' => false, 'comment' => '与统计共用的筛选条件'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending', 'comment' => 'pending/processing/done/failed'])
            ->addColumn('attachment_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('error_msg', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('created_at', 'datetime', [
                'null' => false,
                'default' => 'CURRENT_TIMESTAMP',
            ])
            ->addColumn('finished_at', 'datetime', ['null' => true])
            ->addIndex(['team_id', 'status', 'created_at'], ['name' => 'idx_export_team_status'])
            ->addIndex(['survey_id', 'created_at'], ['name' => 'idx_export_survey'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_export_user'])
            ->create();
    }

    public function down(): void
    {
        $this->dropTable('export_jobs');
    }
}
