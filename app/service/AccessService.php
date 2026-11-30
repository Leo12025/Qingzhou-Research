<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

final class AccessService
{
    public const ROLE_RANK = [
        'viewer' => 1,
        'analyst' => 2,
        'editor' => 3,
        'owner' => 4,
    ];

    public static function teamMembership(int $userId, int $teamId): ?array
    {
        $row = Db::table('team_members')
            ->where('user_id', $userId)
            ->where('team_id', $teamId)
            ->find();

        return self::toArray($row);
    }

    public static function teamRoleAtLeast(int $userId, int $teamId, string $role): bool
    {
        $membership = self::teamMembership($userId, $teamId);
        if ($membership === null || !isset($membership['role'])) {
            return false;
        }

        $current = self::ROLE_RANK[(string) $membership['role']] ?? 0;
        $required = self::ROLE_RANK[$role] ?? PHP_INT_MAX;

        return $current >= $required;
    }

    public static function userIsActive(int $userId): bool
    {
        $row = Db::table('users')
            ->field('id,status')
            ->where('id', $userId)
            ->where('status', 1)
            ->find();

        return $row !== null;
    }

    public static function userTeams(int $userId): array
    {
        $rows = Db::table('team_members')
            ->join('teams', 'teams.id=team_members.team_id')
            ->field('teams.id,teams.name,team_members.role')
            ->where('team_members.user_id', $userId)
            ->order('team_members.id', 'asc')
            ->select();

        return array_map(static function ($row): array {
            return is_array($row) ? $row : $row->toArray();
        }, $rows->toArray());
    }

    public static function teamRole(int $userId, int $teamId): ?string
    {
        $membership = self::teamMembership($userId, $teamId);
        if ($membership === null) {
            return null;
        }

        return (string) ($membership['role'] ?? 'viewer');
    }

    public static function surveyContext(int $surveyId): ?array
    {
        $row = Db::table('surveys')
            ->field('id,team_id,creator_id,status,share_hash')
            ->where('id', $surveyId)
            ->whereNull('deleted_at')
            ->find();

        return self::toArray($row);
    }

    public static function canViewSurvey(int $userId, int $surveyId): bool
    {
        $survey = self::surveyContext($surveyId);
        if ($survey === null) {
            return false;
        }

        $teamId = (int) $survey['team_id'];
        if (self::teamRoleAtLeast($userId, $teamId, 'viewer')) {
            return true;
        }

        return self::surveyPermission($userId, $surveyId) !== null;
    }

    public static function canEditSurvey(int $userId, int $surveyId): bool
    {
        $survey = self::surveyContext($surveyId);
        if ($survey === null) {
            return false;
        }

        $teamId = (int) $survey['team_id'];
        if ((int) $survey['creator_id'] === $userId) {
            return true;
        }

        if (self::teamRoleAtLeast($userId, $teamId, 'editor')) {
            return true;
        }

        $permission = self::surveyPermission($userId, $surveyId);
        if ($permission === null) {
            return false;
        }

        $role = (string) ($permission['role'] ?? '');
        return ($permission['role'] ?? null) === 'owner'
            || in_array($role, ['owner', 'editor'], true);
    }

    public static function canExportPii(int $userId, int $surveyId): bool
    {
        $survey = self::surveyContext($surveyId);
        if ($survey === null) {
            return false;
        }

        if (self::teamRoleAtLeast($userId, (int) $survey['team_id'], 'owner')) {
            return true;
        }

        $permission = self::surveyPermission($userId, $surveyId);
        if ($permission === null) {
            return false;
        }

        $scopes = $permission['scopes_json'] ?? null;
        if (is_string($scopes)) {
            $scopes = json_decode($scopes, true);
        }

        return is_array($scopes) && in_array('pii:export', $scopes, true);
    }

    private static function surveyPermission(int $userId, int $surveyId): ?array
    {
        $row = Db::table('survey_permissions')
            ->where('survey_id', $surveyId)
            ->where('user_id', $userId)
            ->find();

        return self::toArray($row);
    }

    private static function toArray(mixed $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return is_array($row) ? $row : $row->toArray();
    }
}
