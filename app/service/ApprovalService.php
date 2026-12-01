<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;
use Throwable;

final class ApprovalService
{
    public static function index(int $teamId, array $query): array
    {
        $db = Db::table('approval_records')
            ->join('surveys', 'surveys.id=approval_records.survey_id')
            ->join('users applicant', 'applicant.id=approval_records.applicant_id', 'LEFT')
            ->join('users approver', 'approver.id=approval_records.approver_id', 'LEFT')
            ->field(self::fields())
            ->where('approval_records.team_id', $teamId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at');

        $status = trim((string) ($query['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $db->where('approval_records.status', $status);
        }

        $rows = $db->order('approval_records.id', 'desc')
            ->select()
            ->toArray();

        return array_map(static function (array $row): array {
            return self::normalize($row);
        }, $rows);
    }

    public static function approve(int $approvalId, int $userId, int $teamId, array $payload): array
    {
        self::assertDecider($userId, $teamId);
        $approval = self::pending($approvalId, $teamId);
        $comment = self::comment($payload);
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            SurveyService::applyPublication(
                self::surveyRow($approval),
                $userId,
                (int) ($approval['target_version_no'] ?? 0) > 0
                    ? (int) $approval['target_version_no']
                    : null,
                $comment !== '' ? $comment : null
            );

            Db::table('approval_records')->where('id', $approvalId)->update([
                'status' => 'approved',
                'approver_id' => $userId,
                'comment' => $comment,
                'decided_at' => $now,
            ]);
            self::audit($userId, $teamId, (int) $approval['survey_id'], 'approval_approved', [
                'approval_id' => $approvalId,
                'comment' => $comment,
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        try {
            WebhookService::dispatch(
                'approval.approved',
                $teamId,
                (int) $approval['survey_id'],
                'approval:' . $approvalId . ':approved',
                ['comment' => $comment, 'approver_id' => $userId]
            );
        } catch (Throwable $exception) {
            // Webhook 失败不回滚审批结果，失败记录已写入投递日志。
        }

        return [
            'approval' => self::find($approvalId, $teamId),
            'survey' => SurveyService::detail((int) $approval['survey_id'], $userId, $teamId),
        ];
    }

    public static function reject(int $approvalId, int $userId, int $teamId, array $payload): array
    {
        self::assertDecider($userId, $teamId);
        $approval = self::pending($approvalId, $teamId);
        $comment = self::comment($payload);
        if ($comment === '') {
            throw ApiException::validation('驳回原因不能为空', ['comment' => '驳回原因不能为空']);
        }
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            Db::table('approval_records')->where('id', $approvalId)->update([
                'status' => 'rejected',
                'approver_id' => $userId,
                'comment' => $comment,
                'decided_at' => $now,
            ]);
            Db::table('surveys')->where('id', (int) $approval['survey_id'])->update([
                'status' => 'draft',
                'updated_at' => $now,
            ]);
            self::audit($userId, $teamId, (int) $approval['survey_id'], 'approval_rejected', [
                'approval_id' => $approvalId,
                'comment' => $comment,
            ]);
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        try {
            WebhookService::dispatch(
                'approval.rejected',
                $teamId,
                (int) $approval['survey_id'],
                'approval:' . $approvalId . ':rejected',
                ['comment' => $comment, 'approver_id' => $userId]
            );
        } catch (Throwable $exception) {
            // Webhook 失败不回滚审批结果，失败记录已写入投递日志。
        }

        return [
            'approval' => self::find($approvalId, $teamId),
            'survey' => SurveyService::detail((int) $approval['survey_id'], $userId, $teamId),
        ];
    }

    private static function assertDecider(int $userId, int $teamId): void
    {
        if (!AccessService::teamRoleAtLeast($userId, $teamId, 'editor')) {
            throw ApiException::authForbidden();
        }
    }

    private static function pending(int $approvalId, int $teamId): array
    {
        $row = Db::table('approval_records')
            ->join('surveys', 'surveys.id=approval_records.survey_id')
            ->field('approval_records.*,surveys.title AS survey_title,surveys.status AS survey_status')
            ->where('approval_records.id', $approvalId)
            ->where('approval_records.team_id', $teamId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->where('approval_records.status', 'pending')
            ->find();
        if ($row === null) {
            throw ApiException::surveyStateConflict('审批记录不存在或已处理');
        }

        $approval = is_array($row) ? $row : $row->toArray();
        if ((string) ($approval['survey_status'] ?? '') !== 'pending') {
            throw ApiException::surveyStateConflict('问卷当前状态不支持审批');
        }

        return $approval;
    }

    private static function surveyRow(array $approval): array
    {
        $row = Db::table('surveys')
            ->where('id', (int) $approval['survey_id'])
            ->where('team_id', (int) $approval['team_id'])
            ->whereNull('deleted_at')
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function find(int $approvalId, int $teamId): array
    {
        $row = Db::table('approval_records')
            ->join('surveys', 'surveys.id=approval_records.survey_id')
            ->join('users applicant', 'applicant.id=approval_records.applicant_id', 'LEFT')
            ->join('users approver', 'approver.id=approval_records.approver_id', 'LEFT')
            ->field(self::fields())
            ->where('approval_records.id', $approvalId)
            ->where('approval_records.team_id', $teamId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->find();
        if ($row === null) {
            throw ApiException::surveyStateConflict('审批记录不存在');
        }

        return self::normalize(is_array($row) ? $row : $row->toArray());
    }

    private static function fields(): string
    {
        return 'approval_records.id,approval_records.team_id,approval_records.survey_id,'
            . 'approval_records.target_version_no,approval_records.applicant_id,'
            . 'approval_records.approver_id,approval_records.status,approval_records.comment,'
            . 'approval_records.submitted_at,approval_records.decided_at,approval_records.created_at,'
            . 'surveys.title AS survey_title,'
            . 'IFNULL(applicant.real_name, applicant.username) AS applicant_name,'
            . 'IFNULL(approver.real_name, approver.username) AS approver_name';
    }

    private static function normalize(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'team_id' => (int) ($row['team_id'] ?? 0),
            'survey_id' => (int) ($row['survey_id'] ?? 0),
            'target_version_no' => (int) ($row['target_version_no'] ?? 0),
            'applicant_id' => (int) ($row['applicant_id'] ?? 0),
            'applicant_name' => (string) ($row['applicant_name'] ?? ''),
            'approver_id' => !empty($row['approver_id']) ? (int) $row['approver_id'] : null,
            'approver_name' => (string) ($row['approver_name'] ?? ''),
            'status' => (string) ($row['status'] ?? 'pending'),
            'comment' => (string) ($row['comment'] ?? ''),
            'submitted_at' => $row['submitted_at'] ?? null,
            'decided_at' => $row['decided_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'survey_title' => (string) ($row['survey_title'] ?? ''),
        ];
    }

    private static function audit(
        int $userId,
        int $teamId,
        int $surveyId,
        string $action,
        array $detail
    ): void {
        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => $surveyId,
            'action' => $action,
            'target' => 'approval:' . $teamId . ':' . $surveyId,
            'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function comment(array $payload): string
    {
        return mb_substr(trim((string) ($payload['comment'] ?? '')), 0, 500);
    }
}
