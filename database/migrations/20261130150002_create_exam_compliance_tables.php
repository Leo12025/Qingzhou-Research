<?php

use think\migration\Migrator;

class CreateExamComplianceTables extends Migrator
{
    public function up()
    {
        $this->table('exam_papers', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '试卷表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('duration_min', 'integer', ['null' => true, 'comment' => '考试时长，NULL 不限时'])
            ->addColumn('total_score', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => 100])
            ->addColumn('pass_score', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => 60])
            ->addColumn('shuffle_questions', 'tinyinteger', ['null' => false, 'default' => 0])
            ->addColumn('shuffle_options', 'tinyinteger', ['null' => false, 'default' => 0])
            ->addColumn('random_count', 'integer', ['null' => true, 'comment' => '从题库随机抽题数'])
            ->addColumn('max_attempts', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('result_release', 'string', ['limit' => 16, 'null' => false, 'default' => 'immediate', 'comment' => 'immediate/manual/after_close'])
            ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('updated_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)', 'update' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['survey_id'], ['unique' => true, 'name' => 'uk_survey'])
            ->create();

        $this->table('exam_questions', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '试卷题目配置表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('paper_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('question_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('score', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => 1])
            ->addColumn('answer_json', 'json', ['null' => true, 'comment' => '标准答案与解析'])
            ->addColumn('analysis', 'text', ['null' => true])
            ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->addIndex(['paper_id', 'sort_order'], ['name' => 'idx_paper'])
            ->create();

        $this->table('exam_attempts', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '考试作答记录表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('paper_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('attempt_no', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('started_at', 'datetime', ['limit' => 3, 'null' => false])
            ->addColumn('submitted_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addColumn('score', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'in_progress', 'comment' => 'in_progress/submitted/graded'])
            ->addIndex(['paper_id', 'user_id', 'attempt_no'], ['name' => 'idx_paper_user'])
            ->addIndex(['session_id'], ['name' => 'idx_session'])
            ->create();

        $this->table('exam_review_items', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '主观题人工阅卷表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('attempt_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('question_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('review_score', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => true])
            ->addColumn('reviewer_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('comment', 'text', ['null' => true])
            ->addColumn('reviewed_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addIndex(['attempt_id', 'question_id'], ['unique' => true, 'name' => 'uk_attempt_question'])
            ->create();

        $this->table('notifications', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '站内消息表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('type', 'string', ['limit' => 32, 'null' => false, 'comment' => 'export/approval/ai/exam/system'])
            ->addColumn('title', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('content_json', 'json', ['null' => true])
            ->addColumn('is_read', 'tinyinteger', ['null' => false, 'default' => 0])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addColumn('read_at', 'datetime', ['limit' => 3, 'null' => true])
            ->addIndex(['user_id', 'is_read', 'created_at'], ['name' => 'idx_user_read'])
            ->create();

        $this->table('consent_records', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '敏感信息同意记录表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('policy_version', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('scopes_json', 'json', ['null' => false, 'comment' => '同意收集的敏感字段范围'])
            ->addColumn('action', 'string', ['limit' => 16, 'null' => false, 'comment' => 'granted/revoked'])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['survey_id', 'session_id'], ['name' => 'idx_survey_session'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user'])
            ->create();

        $this->table('survey_permissions', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '问卷级授权表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('survey_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('role', 'string', ['limit' => 20, 'null' => false, 'comment' => 'owner/editor/analyst/viewer'])
            ->addColumn('scopes_json', 'json', ['null' => true, 'comment' => '问卷级细粒度授权，如 pii:export'])
            ->addColumn('created_at', 'datetime', ['limit' => 3, 'null' => false, 'default' => 'CURRENT_TIMESTAMP(3)'])
            ->addIndex(['survey_id', 'user_id'], ['unique' => true, 'name' => 'uk_survey_user'])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('survey_permissions');
        $this->dropTable('consent_records');
        $this->dropTable('notifications');
        $this->dropTable('exam_review_items');
        $this->dropTable('exam_attempts');
        $this->dropTable('exam_questions');
        $this->dropTable('exam_papers');
    }
}
