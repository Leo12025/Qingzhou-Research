<?php

declare(strict_types=1);

use think\migration\Migrator;

class HardenExamRuntime extends Migrator
{
    public function up(): void
    {
        $answerSessions = $this->table('answer_sessions');
        if (!$answerSessions->hasColumn('trusted_identity')) {
            $answerSessions->addColumn('trusted_identity', 'string', [
                'limit' => 128,
                'null' => true,
                'comment' => '服务端签名设备凭证标识',
            ])->update();
        }
        $answerSessions = $this->table('answer_sessions');
        if (!$answerSessions->hasIndexByName('idx_answer_trusted')) {
            $answerSessions->addIndex(['trusted_identity'], ['name' => 'idx_answer_trusted'])->update();
        }

        $examAttempts = $this->table('exam_attempts');
        if (!$examAttempts->hasColumn('trusted_identity')) {
            $examAttempts->addColumn('trusted_identity', 'string', [
                'limit' => 128,
                'null' => true,
                'comment' => '服务端签名设备凭证标识',
            ])->update();
        }
        $examAttempts = $this->table('exam_attempts');
        if (!$examAttempts->hasIndexByName('idx_paper_trusted')) {
            $examAttempts->addIndex(['paper_id', 'trusted_identity'], ['name' => 'idx_paper_trusted'])->update();
        }

        $examEvents = $this->table('exam_events');
        if (!$examEvents->hasColumn('event_id')) {
            $examEvents->addColumn('event_id', 'string', [
                'limit' => 64,
                'null' => true,
                'comment' => '客户端事件幂等键',
            ])->update();
        }
        $examEvents = $this->table('exam_events');
        if (!$examEvents->hasIndexByName('uk_session_event')) {
            $examEvents->addIndex(['session_id', 'event_id'], [
                'unique' => true,
                'name' => 'uk_session_event',
            ])->update();
        }
    }

    public function down(): void
    {
        $examEvents = $this->table('exam_events');
        if ($examEvents->hasIndexByName('uk_session_event')) {
            $this->execute('ALTER TABLE `exam_events` DROP INDEX `uk_session_event`');
        }
        $examEvents = $this->table('exam_events');
        if ($examEvents->hasColumn('event_id')) {
            $this->execute('ALTER TABLE `exam_events` DROP COLUMN `event_id`');
        }

        $examAttempts = $this->table('exam_attempts');
        if ($examAttempts->hasIndexByName('idx_paper_trusted')) {
            $this->execute('ALTER TABLE `exam_attempts` DROP INDEX `idx_paper_trusted`');
        }
        $examAttempts = $this->table('exam_attempts');
        if ($examAttempts->hasColumn('trusted_identity')) {
            $this->execute('ALTER TABLE `exam_attempts` DROP COLUMN `trusted_identity`');
        }

        $answerSessions = $this->table('answer_sessions');
        if ($answerSessions->hasIndexByName('idx_answer_trusted')) {
            $this->execute('ALTER TABLE `answer_sessions` DROP INDEX `idx_answer_trusted`');
        }
        $answerSessions = $this->table('answer_sessions');
        if ($answerSessions->hasColumn('trusted_identity')) {
            $this->execute('ALTER TABLE `answer_sessions` DROP COLUMN `trusted_identity`');
        }
    }
}
