<?php

use think\migration\Migrator;

class CreateSurveyShareHashes extends Migrator
{
    public function up()
    {
        $this->table('survey_share_hashes', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '问卷短链历史',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('share_hash', 'string', ['limit' => 16, 'null' => false, 'comment' => '短链 hash'])
            ->addColumn('version_id', 'biginteger', ['signed' => false, 'null' => true, 'comment' => '对应的问卷版本'])
            ->addColumn('is_current', 'boolean', ['null' => false, 'default' => 0, 'comment' => '是否当前短链'])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['share_hash'], ['unique' => true, 'name' => 'uk_share_hash_history'])
            ->addIndex(['survey_id', 'is_current'], ['name' => 'idx_survey_current_hash'])
            ->create();

        $this->execute('INSERT INTO `survey_share_hashes` (`survey_id`, `share_hash`, `version_id`, `is_current`, `created_at`) SELECT `id`, `share_hash`, `current_version_id`, 1, NOW() FROM `surveys` WHERE `deleted_at` IS NULL');
    }

    public function down()
    {
        $this->table('survey_share_hashes')->drop()->save();
    }
}
