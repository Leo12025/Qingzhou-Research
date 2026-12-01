<?php

declare(strict_types=1);

use think\migration\Migrator;

class HardenExamRuntime extends Migrator
{
    public function up(): void
    {
        $this->table('answer_sessions')
            ->addColumn('trusted_identity', 'string', [
                'limit' => 128,
                'null' => true,
                'comment' => '服务端签名设备凭证标识',
            ])
            ->addIndex(['trusted_identity'], ['name' => 'idx_answer_trusted'])
            ->update();

        $this->table('exam_attempts')
            ->addColumn('trusted_identity', 'string', [
                'limit' => 128,
                'null' => true,
                'comment' => '服务端签名设备凭证标识',
            ])
            ->addIndex(['paper_id', 'trusted_identity'], ['name' => 'idx_paper_trusted'])
            ->update();

        $this->table('exam_events')
            ->addColumn('event_id', 'string', [
                'limit' => 64,
                'null' => true,
                'comment' => '客户端事件幂等键',
            ])
            ->addIndex(['session_id', 'event_id'], [
                'unique' => true,
                'name' => 'uk_session_event',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE `exam_events` DROP INDEX `uk_session_event`');
        $this->execute('ALTER TABLE `exam_events` DROP COLUMN `event_id`');
        $this->execute('ALTER TABLE `exam_attempts` DROP INDEX `idx_paper_trusted`');
        $this->execute('ALTER TABLE `exam_attempts` DROP COLUMN `trusted_identity`');
        $this->execute('ALTER TABLE `answer_sessions` DROP INDEX `idx_answer_trusted`');
        $this->execute('ALTER TABLE `answer_sessions` DROP COLUMN `trusted_identity`');
    }
}
