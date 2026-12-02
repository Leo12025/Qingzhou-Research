<?php

use think\migration\Migrator;

class SyncTeamWecomEnabled extends Migrator
{
    public function up()
    {
        $teams = $this->table('teams');
        if (!$teams->hasColumn('wecom_enabled') || !$teams->hasColumn('advanced_enabled')) {
            return;
        }

        // 修复只勾选了“高级团队”但企微开关未同步的历史数据。
        $this->execute('UPDATE teams SET wecom_enabled = 1 WHERE advanced_enabled = 1 AND wecom_enabled <> 1');
    }

    public function down()
    {
        // 历史开关状态不可恢复，保留同步结果。
    }
}
