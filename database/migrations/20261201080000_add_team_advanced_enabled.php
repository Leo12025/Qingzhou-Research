<?php

use think\migration\Migrator;

class AddTeamAdvancedEnabled extends Migrator
{
    public function up()
    {
        $teams = $this->table('teams');
        if (!$teams->hasColumn('advanced_enabled')) {
            $teams->addColumn('advanced_enabled', 'boolean', [
                'null' => false,
                'default' => 0,
                'comment' => '团队高级功能开关：企微投放与考试模式',
            ])->update();
        }

        $this->execute('UPDATE teams SET advanced_enabled = 1 WHERE wecom_enabled = 1 OR id IN (SELECT team_id FROM wecom_configs WHERE status = 1) OR id IN (SELECT team_id FROM exam_papers) OR id IN (SELECT team_id FROM surveys WHERE type = \'exam\')');
        $this->execute('UPDATE teams SET wecom_enabled = 1 WHERE advanced_enabled = 1');
    }

    public function down()
    {
        $teams = $this->table('teams');
        if ($teams->hasColumn('advanced_enabled')) {
            $teams->removeColumn('advanced_enabled')->update();
        }
    }
}
