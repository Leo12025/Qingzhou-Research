<?php

use think\migration\Migrator;

class AddDraftAndAnswerSessionColumns extends Migrator
{
    public function up()
    {
        $surveys = $this->table('surveys');
        if (!$surveys->hasColumn('draft_json')) {
            $this->execute('ALTER TABLE `surveys` ADD COLUMN `draft_json` LONGTEXT NULL COMMENT \'编辑器草稿 JSON\' AFTER `description`');
        }

        $answers = $this->table('answers');
        if (!$answers->hasColumn('session_id')) {
            $this->execute('ALTER TABLE `answers` ADD COLUMN `session_id` BIGINT UNSIGNED NULL COMMENT \'答题会话 ID，草稿答案 upsert 用\' AFTER `record_id`');
        }

        $answers = $this->table('answers');
        if (!$answers->hasIndexByName('uk_session_question')) {
            $this->execute('ALTER TABLE `answers` ADD UNIQUE KEY `uk_session_question` (`session_id`, `question_id`)');
        }
    }

    public function down()
    {
        $answers = $this->table('answers');
        if ($answers->hasIndexByName('uk_session_question')) {
            $this->execute('ALTER TABLE `answers` DROP INDEX `uk_session_question`');
        }

        $answers = $this->table('answers');
        if ($answers->hasColumn('session_id')) {
            $this->execute('ALTER TABLE `answers` DROP COLUMN `session_id`');
        }

        $surveys = $this->table('surveys');
        if ($surveys->hasColumn('draft_json')) {
            $this->execute('ALTER TABLE `surveys` DROP COLUMN `draft_json`');
        }
    }
}
