<?php

declare(strict_types=1);

use think\migration\Migrator;

class AddExamRuntimeColumns extends Migrator
{
    public function up(): void
    {
        $this->addColumns('exam_papers', [
            'release_at' => ['datetime', ['null' => true, 'comment' => '定时释放时间']],
        ]);

        $this->addColumns('exam_attempts', [
            'deadline_at' => ['datetime', ['null' => true, 'comment' => '考试截止时间']],
            'question_order_json' => ['text', ['null' => true, 'comment' => '本次作答题目顺序']],
            'option_order_json' => ['text', ['null' => true, 'comment' => '本次作答选项顺序']],
            'objective_score' => ['decimal', ['precision' => 10, 'scale' => 2, 'null' => true]],
            'review_score' => ['decimal', ['precision' => 10, 'scale' => 2, 'null' => true]],
            'is_pass' => ['tinyinteger', ['null' => true]],
            'released_at' => ['datetime', ['null' => true]],
            'release_at' => ['datetime', ['null' => true]],
            'cheat_count' => ['integer', ['null' => false, 'default' => 0]],
        ]);

        $this->addColumns('answers', [
            'is_correct' => ['tinyinteger', ['null' => true]],
            'review_status' => ['string', ['limit' => 16, 'null' => false, 'default' => 'objective']],
        ]);

        $this->addColumns('exam_review_items', [
            'question_code' => ['string', ['limit' => 32, 'null' => true]],
            'max_score' => ['decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => 0]],
            'status' => ['string', ['limit' => 16, 'null' => false, 'default' => 'pending']],
        ]);

        if (!$this->hasTable('exam_events')) {
            $this->table('exam_events', [
                'id' => false,
                'primary_key' => ['id'],
                'engine' => 'InnoDB',
                'collation' => 'utf8mb4_general_ci',
                'comment' => '考试行为事件表',
            ])
                ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
                ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
                ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
                ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => false])
                ->addColumn('attempt_id', 'biginteger', ['signed' => false, 'null' => true])
                ->addColumn('event_type', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('payload_json', 'json', ['null' => true])
                ->addColumn('created_at', 'datetime', [
                    'limit' => 3,
                    'null' => false,
                    'default' => 'CURRENT_TIMESTAMP(3)',
                ])
                ->addIndex(['team_id', 'survey_id', 'created_at'], ['name' => 'idx_exam_event_scope'])
                ->addIndex(['session_id'], ['name' => 'idx_exam_event_session'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('exam_events')) {
            $this->dropTable('exam_events');
        }

        $this->removeColumns('exam_review_items', ['status', 'max_score', 'question_code']);
        $this->removeColumns('answers', ['review_status', 'is_correct']);
        $this->removeColumns('exam_attempts', [
            'cheat_count',
            'release_at',
            'released_at',
            'is_pass',
            'review_score',
            'objective_score',
            'option_order_json',
            'question_order_json',
            'deadline_at',
        ]);
        $this->removeColumns('exam_papers', ['release_at']);
    }

    private function addColumns(string $table, array $columns): void
    {
        $schema = $this->table($table);
        $changed = false;
        foreach ($columns as $name => $definition) {
            if ($schema->hasColumn($name)) {
                continue;
            }
            $schema->addColumn($name, $definition[0], $definition[1]);
            $changed = true;
        }
        if ($changed) {
            $schema->update();
        }
    }

    private function removeColumns(string $table, array $columns): void
    {
        if (!$this->hasTable($table)) {
            return;
        }
        $schema = $this->table($table);
        $changed = false;
        foreach ($columns as $name) {
            if (!$schema->hasColumn($name)) {
                continue;
            }
            $schema->removeColumn($name);
            $changed = true;
        }
        if ($changed) {
            $schema->update();
        }
    }
}
