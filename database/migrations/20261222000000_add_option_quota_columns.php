<?php

declare(strict_types=1);

use think\migration\Migrator;

class AddOptionQuotaColumns extends Migrator
{
    public function up(): void
    {
        $options = $this->table('options');
        if (!$options->hasColumn('quota')) {
            $options->addColumn('quota', 'integer', [
                'null' => true,
                'default' => null,
                'comment' => '选项名额上限，NULL 表示不限',
            ])->update();
        }
        $options = $this->table('options');
        if (!$options->hasColumn('quota_used')) {
            $options->addColumn('quota_used', 'integer', [
                'null' => false,
                'default' => 0,
                'comment' => '已占用名额，提交时原子累加',
            ])->update();
        }
    }

    public function down(): void
    {
        $options = $this->table('options');
        if ($options->hasColumn('quota_used')) {
            $options->removeColumn('quota_used')->update();
        }
        $options = $this->table('options');
        if ($options->hasColumn('quota')) {
            $options->removeColumn('quota')->update();
        }
    }
}
