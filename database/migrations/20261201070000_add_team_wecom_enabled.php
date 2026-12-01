<?php

use think\migration\Migrator;

class AddTeamWecomEnabled extends Migrator
{
    public function up()
    {
        $teams = $this->table('teams');
        if (!$teams->hasColumn('wecom_enabled')) {
            $teams->addColumn('wecom_enabled', 'boolean', [
                'null' => false,
                'default' => 0,
                'comment' => '团队级企微高级功能开关',
            ])->update();
        }

        $this->execute('UPDATE teams SET wecom_enabled = 1 WHERE id IN (SELECT team_id FROM wecom_configs WHERE status = 1)');
    }

    public function down()
    {
        $teams = $this->table('teams');
        if ($teams->hasColumn('wecom_enabled')) {
            $teams->removeColumn('wecom_enabled')->update();
        }
    }
}
