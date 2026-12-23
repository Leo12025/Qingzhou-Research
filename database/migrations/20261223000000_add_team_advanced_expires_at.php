<?php

use think\migration\Migrator;

class AddTeamAdvancedExpiresAt extends Migrator
{
    public function up()
    {
        $teams = $this->table('teams');
        if (!$teams->hasColumn('advanced_expires_at')) {
            $teams->addColumn('advanced_expires_at', 'datetime', [
                'null' => true,
                'default' => null,
                'comment' => '高级功能到期时间，NULL 表示长期有效',
            ])->update();
        }
        $this->execute('UPDATE teams SET wecom_enabled = advanced_enabled');
    }

    public function down()
    {
        $teams = $this->table('teams');
        if ($teams->hasColumn('advanced_expires_at')) {
            $teams->removeColumn('advanced_expires_at')->update();
        }
    }
}
