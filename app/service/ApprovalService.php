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
            ->field(
                'approval_records.id,approval_records.team_id,approval_records.survey_id,'
                . 'approval_records.target_version_no,approval_records.applicant_id,'
                . 'approval_records.approver_id,approval_records.status,approval_records.comment,'
                . 'approval_records.submitted_at,approval_records.decided_at,approval_records.created_at,'
                . 'surveys.title AS survey_title'
            )
            ->where('approval_records.team_id', $teamId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at');

        $status = trim((string) ($query['status'] ?? ''));
        if ($status !== '') {
            $db->where('approval_records.status', $status);
        }

        return $db->order('approval_records.id', 'desc')
            ->select()
            ->toArray();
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
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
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
            Db::commit();
        } catch (Throwable $exception) {
            Db::rollback();
            throw $exception;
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
            ->field(
                'approval_records.id,approval_records.team_id,approval_records.survey_id,'
                . 'approval_records.target_version_no,approval_records.applicant_id,'
                . 'approval_records.approver_id,approval_records.status,approval_records.comment,'
                . 'approval_records.submitted_at,approval_records.decided_at,approval_records.created_at,'
                . 'surveys.title AS survey_title'
            )
            ->where('approval_records.id', $approvalId)
            ->where('approval_records.team_id', $teamId)
            ->where('surveys.team_id', $teamId)
            ->whereNull('surveys.deleted_at')
            ->find();
        if ($row === null) {
            throw ApiException::surveyStateConflict('审批记录不存在');
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function comment(array $payload): string
    {
        return mb_substr(trim((string) ($payload['comment'] ?? '')), 0, 500);
    }
}
