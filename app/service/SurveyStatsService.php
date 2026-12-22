<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class SurveyStatsService
{
    private const RESPONSE_CODE = '__RESPONSE__';
    private const COUNTED_CODE = '__COUNTED__';
    private const NO_OPTION = '0';
    private const DIM_ALL = 'all';

    public static function stats(int $surveyId, int $userId, int $teamId, array $query = []): array
    {
        $survey = self::survey($surveyId, $userId, $teamId);
        $filters = self::normalizeFilters($surveyId, $query);
        $useAggregates = self::canUseAggregates($surveyId, $filters);

        if ($useAggregates) {
            if ($filters['dimension_key'] === self::DIM_ALL) {
                $responseCount = self::dailyResponseCount($surveyId, $filters);
                $trend = self::dailyTrend($surveyId, $filters);
            } else {
                $responseCount = self::sentinelCount($surveyId, $filters['dimension_key'], $filters['dimension_value']);
                $trend = self::realtimeTrend($surveyId, $teamId, $filters);
            }
            [$answered, $optionCounts] = self::aggregateQuestionCounts($surveyId, $filters);
        } else {
            $responseCount = self::selectedRecordCount($surveyId, $teamId, $filters);
            $trend = self::realtimeTrend($surveyId, $teamId, $filters);
            [$answered, $optionCounts] = self::realtimeQuestionCounts($surveyId, $teamId, $filters);
        }

        $validCount = $filters['status'] === 'valid'
            ? $responseCount
            : self::countValidRecords($surveyId, $teamId, $filters);
        $avgDuration = self::averageDuration($surveyId, $teamId, $filters);
        $sessionCount = self::sessionCount($surveyId, $teamId, $filters);
        $questions = self::buildQuestions($survey, $answered, $optionCounts);

        return [
            'overview' => [
                'response_count' => $responseCount,
                'total' => $responseCount,
                'valid' => $validCount,
                'completion_rate' => $sessionCount > 0
                    ? round($responseCount / $sessionCount * 100, 2)
                    : 0.0,
                'avg_duration_sec' => $avgDuration,
                'avg_duration' => $avgDuration,
            ],
            'questions' => $questions,
            'trend' => $trend,
        ];
    }

    public static function responses(int $surveyId, int $userId, int $teamId, array $query): array
    {
        $survey = self::survey($surveyId, $userId, $teamId);
        $filters = self::normalizeFilters($surveyId, $query);
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));

        $recordsQuery = self::recordsQuery($surveyId, $teamId, $filters);
        $total = (clone $recordsQuery)->count();
        $records = $recordsQuery
            ->field('answer_records.*')
            ->order('answer_records.submitted_at', 'desc')
            ->order('answer_records.id', 'desc')
            ->page($page, $perPage)
            ->select()
            ->toArray();

        $recordIds = array_map(static fn(array $row): int => (int) $row['id'], $records);
        $rawAnswers = self::answersForRecords($surveyId, $teamId, $filters, $recordIds);
        $answersByRecord = [];
        foreach ($rawAnswers as $row) {
            $answersByRecord[(int) $row['record_id']][] = self::formatAnswer($row);
        }

        $titleMap = self::titleMap($survey);
        $items = array_map(static function (array $row) use ($answersByRecord, $titleMap): array {
            $recordId = (int) $row['id'];
            $answers = $answersByRecord[$recordId] ?? [];
            foreach ($answers as &$answer) {
                $answer['title'] = $titleMap[$answer['question_code']] ?? '';
            }
            unset($answer);

            $region = json_decode((string) ($row['region_json'] ?? ''), true);

            return [
                'id' => $recordId,
                'submitted_at' => $row['submitted_at'] ?? null,
                'duration_sec' => (int) ($row['duration_sec'] ?? 0),
                'channel_id' => isset($row['channel_id']) ? (int) $row['channel_id'] : null,
                'region' => is_array($region) ? $region : [],
                'status' => (string) ($row['status'] ?? ''),
                'answers' => $answers,
            ];
        }, $records);

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => $page * $perPage < $total,
        ];
    }

    /**
     * 导出与统计共用同一套筛选、权限和查询入口。
     */
    public static function exportData(int $surveyId, int $userId, int $teamId, array $filters): array
    {
        $survey = self::survey($surveyId, $userId, $teamId);
        $normalized = self::normalizeFilters($surveyId, $filters);

        $records = self::recordsQuery($surveyId, $teamId, $normalized)
            ->field('answer_records.*')
            ->order('answer_records.submitted_at', 'desc')
            ->order('answer_records.id', 'desc')
            ->select()
            ->toArray();
        $recordIds = array_map(static fn(array $row): int => (int) $row['id'], $records);

        return [
            'survey' => $survey,
            'filters' => $normalized,
            'records' => $records,
            'answers_by_record' => self::answersForRecords($surveyId, $teamId, $normalized, $recordIds),
            'question_map' => self::questionMap($survey),
        ];
    }

    public static function requireSurvey(int $surveyId, int $userId, int $teamId): array
    {
        $row = Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find();
        if ($row === null || !AccessService::canViewSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }

        return is_array($row) ? $row : $row->toArray();
    }

    /**
     * 统计、答卷明细和导出共用的筛选条件规范化。
     */
    public static function normalizeFilters(int $surveyId, array $query): array
    {
        $channelId = 0;
        if (trim((string) ($query['channel_id'] ?? '')) !== '') {
            $channelId = self::resolveChannel($surveyId, (string) $query['channel_id']);
        }

        $dimension = strtolower(trim((string) ($query['dimension'] ?? '')));
        $value = trim((string) ($query['value'] ?? ''));
        if ($dimension !== '' && !in_array($dimension, ['channel', 'region'], true)) {
            throw ApiException::validation('不支持的统计维度', [
                'dimension' => ['仅支持 channel 或 region'],
            ]);
        }
        if ($dimension === 'channel' && $value !== '' && $channelId === 0) {
            $channelId = self::resolveChannel($surveyId, $value);
        }

        $region = trim((string) ($query['region'] ?? ''));
        if ($region === '' && $dimension === 'region') {
            $region = $value;
        }

        $status = strtolower(trim((string) ($query['status'] ?? 'valid')));
        if ($status === '') {
            $status = 'valid';
        }
        if (!in_array($status, ['valid', 'invalid', 'all'], true)) {
            throw ApiException::validation('答卷状态不合法', [
                'status' => ['仅支持 valid、invalid 或 all'],
            ]);
        }

        $dateFrom = self::normalizeDate($query['date_from'] ?? null, false);
        $dateTo = self::normalizeDate($query['date_to'] ?? null, true);
        if ($dateFrom !== null && $dateTo !== null && strtotime($dateFrom) > strtotime($dateTo)) {
            throw ApiException::validation('时间范围不合法', [
                'date_from' => ['开始时间不能晚于结束时间'],
            ]);
        }

        $dimensionKey = self::DIM_ALL;
        $dimensionValue = self::DIM_ALL;
        if ($channelId !== 0 && $region !== '') {
            $dimensionKey = 'multi';
            $dimensionValue = 'multi';
        } elseif ($channelId !== 0) {
            $dimensionKey = 'channel';
            $dimensionValue = (string) $channelId;
        } elseif ($region !== '') {
            $dimensionKey = 'region';
            $dimensionValue = $region;
        }

        return [
            'channel_id' => $channelId,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'region' => $region,
            'status' => $status,
            'dimension' => $dimension,
            'value' => $value,
            'dimension_key' => $dimensionKey,
            'dimension_value' => $dimensionValue,
        ];
    }

    /**
     * @param mixed $query think\db\Query
     * @return mixed
     */
    public static function applyRecordFilters($query, array $filters, string $alias = 'answer_records')
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        if ((int) ($filters['channel_id'] ?? 0) !== 0) {
            $query->where($prefix . 'channel_id', (int) $filters['channel_id']);
        }
        if (!empty($filters['date_from'])) {
            $query->where($prefix . 'submitted_at', '>=', (string) $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $query->where($prefix . 'submitted_at', '<=', (string) $filters['date_to']);
        }
        if (trim((string) ($filters['region'] ?? '')) !== '') {
            $query->whereRaw("JSON_SEARCH({$prefix}region_json, 'one', ?) IS NOT NULL", [
                (string) $filters['region'],
            ]);
        }
        if (($filters['status'] ?? 'valid') !== 'all') {
            $query->where($prefix . 'status', (string) $filters['status']);
        }

        return $query;
    }

    /**
     * 答卷提交成功后回写聚合表；重复调用不会重复计数。
     */
    public static function incrementAggregates(int $surveyId, int $recordId, array $validated): void
    {
        $row = Db::table('answer_records')
            ->where('id', $recordId)
            ->where('survey_id', $surveyId)
            ->find();
        if ($row === null) {
            return;
        }
        $record = is_array($row) ? $row : $row->toArray();
        $valid = (string) ($record['status'] ?? '') === 'valid';
        $now = date('Y-m-d H:i:s');

        $marker = [
            'survey_id' => $surveyId,
            'question_code' => self::COUNTED_CODE,
            'option_code' => (string) $recordId,
            'dimension_key' => self::DIM_ALL,
            'dimension_value' => self::DIM_ALL,
        ];
        if (Db::table('survey_stats')->where($marker)->find() !== null) {
            return;
        }
        Db::table('survey_stats')->insert($marker + ['cnt' => 1, 'updated_at' => $now]);

        $statDate = date('Y-m-d', (int) strtotime((string) ($record['submitted_at'] ?? $now)));
        $daily = Db::table('survey_daily_stats')
            ->where('survey_id', $surveyId)
            ->where('stat_date', $statDate)
            ->find();
        if ($daily === null) {
            Db::table('survey_daily_stats')->insert([
                'survey_id' => $surveyId,
                'stat_date' => $statDate,
                'views' => 0,
                'starts' => 0,
                'submits' => 1,
                'valid_submits' => $valid ? 1 : 0,
            ]);
        } else {
            Db::table('survey_daily_stats')
                ->where('survey_id', $surveyId)
                ->where('stat_date', $statDate)
                ->setInc('submits', 1);
            if ($valid) {
                Db::table('survey_daily_stats')
                    ->where('survey_id', $surveyId)
                    ->where('stat_date', $statDate)
                    ->setInc('valid_submits', 1);
            }
        }

        $dimensions = self::recordDimensions($record);
        self::incrementStat($surveyId, self::RESPONSE_CODE, self::NO_OPTION, $dimensions, $now);

        $optionMap = self::optionCodeMap($surveyId);
        foreach ($validated as $answer) {
            if (!is_array($answer)) {
                continue;
            }
            $code = strtoupper(trim((string) ($answer['question_code'] ?? '')));
            if ($code === '') {
                continue;
            }
            self::incrementStat($surveyId, $code, self::NO_OPTION, $dimensions, $now);

            $answerJson = $answer['answer_json'] ?? [];
            if (!is_array($answerJson)) {
                continue;
            }
            foreach (self::extractOptionCodes($answerJson, $optionMap) as $optionCode) {
                self::incrementStat($surveyId, $code, $optionCode, $dimensions, $now);
            }
        }

        if ($valid) {
            Db::table('surveys')->where('id', $surveyId)->setInc('response_count', 1);
        }
    }

    private static function survey(int $surveyId, int $userId, int $teamId): array
    {
        return self::requireSurvey($surveyId, $userId, $teamId);
    }

    /**
     * @param mixed $query think\db\Query
     * @return mixed
     */
    private static function recordsQuery(int $surveyId, int $teamId, array $filters)
    {
        $query = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at');

        return self::applyRecordFilters($query, $filters);
    }

    /**
     * @param mixed $query think\db\Query
     * @return mixed
     */
    private static function answersQuery(int $surveyId, int $teamId, array $filters)
    {
        $query = Db::table('answers')
            ->join('answer_records', 'answer_records.id=answers.record_id')
            ->join('surveys', 'surveys.id=answers.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at');

        return self::applyRecordFilters($query, $filters);
    }

    private static function answersForRecords(
        int $surveyId,
        int $teamId,
        array $filters,
        array $recordIds
    ): array {
        if ($recordIds === []) {
            return [];
        }

        $query = self::answersQuery($surveyId, $teamId, $filters);
        if (count($recordIds) <= 500) {
            $query->whereIn('answers.record_id', $recordIds);
        }
        $rows = $query
            ->field('answers.*')
            ->order('answers.id', 'asc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            return is_array($row) ? $row : $row->toArray();
        }, $rows);
    }

    private static function canUseAggregates(int $surveyId, array $filters): bool
    {
        if ($filters['status'] !== 'valid' || $filters['dimension_key'] === 'multi') {
            return false;
        }

        $sentinel = Db::table('survey_stats')
            ->where('survey_id', $surveyId)
            ->where('question_code', self::RESPONSE_CODE)
            ->where('option_code', self::NO_OPTION)
            ->where('dimension_key', $filters['dimension_key'])
            ->where('dimension_value', $filters['dimension_value'])
            ->find();
        if ($sentinel === null) {
            return false;
        }

        if ($filters['dimension_key'] === self::DIM_ALL) {
            return Db::table('survey_daily_stats')->where('survey_id', $surveyId)->count() > 0;
        }

        return true;
    }

    private static function sentinelCount(int $surveyId, string $dimensionKey, string $dimensionValue): int
    {
        $row = Db::table('survey_stats')
            ->where('survey_id', $surveyId)
            ->where('question_code', self::RESPONSE_CODE)
            ->where('option_code', self::NO_OPTION)
            ->where('dimension_key', $dimensionKey)
            ->where('dimension_value', $dimensionValue)
            ->field('cnt')
            ->find();

        return (int) ($row['cnt'] ?? 0);
    }

    private static function dailyResponseCount(int $surveyId, array $filters): int
    {
        $query = Db::table('survey_daily_stats')
            ->where('survey_id', $surveyId)
            ->field('SUM(valid_submits) AS cnt');
        if (!empty($filters['date_from'])) {
            $query->where('stat_date', '>=', substr((string) $filters['date_from'], 0, 10));
        }
        if (!empty($filters['date_to'])) {
            $query->where('stat_date', '<=', substr((string) $filters['date_to'], 0, 10));
        }
        $row = $query->find();

        return (int) ($row['cnt'] ?? 0);
    }

    private static function dailyTrend(int $surveyId, array $filters): array
    {
        $query = Db::table('survey_daily_stats')
            ->where('survey_id', $surveyId)
            ->field('stat_date AS date, valid_submits AS count')
            ->order('stat_date', 'asc');
        if (!empty($filters['date_from'])) {
            $query->where('stat_date', '>=', substr((string) $filters['date_from'], 0, 10));
        }
        if (!empty($filters['date_to'])) {
            $query->where('stat_date', '<=', substr((string) $filters['date_to'], 0, 10));
        }

        return array_map(static function ($row): array {
            return [
                'date' => (string) $row['date'],
                'count' => (int) $row['count'],
            ];
        }, $query->select()->toArray());
    }

    private static function realtimeTrend(int $surveyId, int $teamId, array $filters): array
    {
        $rows = self::recordsQuery($surveyId, $teamId, $filters)
            ->field('DATE(answer_records.submitted_at) AS date,COUNT(*) AS count')
            ->group('DATE(answer_records.submitted_at)')
            ->order('date', 'asc')
            ->select()
            ->toArray();

        return array_map(static function ($row): array {
            return [
                'date' => (string) $row['date'],
                'count' => (int) $row['count'],
            ];
        }, $rows);
    }

    private static function selectedRecordCount(int $surveyId, int $teamId, array $filters): int
    {
        return (int) (clone self::recordsQuery($surveyId, $teamId, $filters))->count();
    }

    private static function countValidRecords(int $surveyId, int $teamId, array $filters): int
    {
        $validFilters = $filters;
        $validFilters['status'] = 'valid';

        return self::selectedRecordCount($surveyId, $teamId, $validFilters);
    }

    private static function averageDuration(int $surveyId, int $teamId, array $filters): int
    {
        $row = self::recordsQuery($surveyId, $teamId, $filters)
            ->field('AVG(answer_records.duration_sec) AS avg_duration')
            ->find();

        return (int) round((float) ($row['avg_duration'] ?? 0));
    }

    private static function sessionCount(int $surveyId, int $teamId, array $filters): int
    {
        $query = Db::table('answer_sessions')
            ->join('surveys', 'surveys.id=answer_sessions.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at');
        if ((int) ($filters['channel_id'] ?? 0) !== 0) {
            $query->where('answer_sessions.channel_id', (int) $filters['channel_id']);
        }
        if (!empty($filters['date_from'])) {
            $query->where('answer_sessions.started_at', '>=', (string) $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $query->where('answer_sessions.started_at', '<=', (string) $filters['date_to']);
        }

        return (int) $query->count();
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private static function aggregateQuestionCounts(int $surveyId, array $filters): array
    {
        $rows = Db::table('survey_stats')
            ->where('survey_id', $surveyId)
            ->whereNotIn('question_code', [self::RESPONSE_CODE, self::COUNTED_CODE])
            ->where('dimension_key', $filters['dimension_key'])
            ->where('dimension_value', $filters['dimension_value'])
            ->select()
            ->toArray();

        return self::collectQuestionCounts($rows);
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private static function realtimeQuestionCounts(int $surveyId, int $teamId, array $filters): array
    {
        $answeredRows = self::answersQuery($surveyId, $teamId, $filters)
            ->field('answers.question_code,COUNT(*) AS cnt')
            ->group('answers.question_code')
            ->select()
            ->toArray();
        $answerRows = self::answersQuery($surveyId, $teamId, $filters)
            ->field('answers.question_code,answers.answer_json')
            ->select()
            ->toArray();

        $optionMap = self::optionCodeMap($surveyId);
        $optionCounts = [];
        foreach ($answerRows as $row) {
            $code = strtoupper((string) ($row['question_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $json = json_decode((string) ($row['answer_json'] ?? ''), true);
            if (!is_array($json)) {
                continue;
            }
            foreach (self::extractOptionCodes($json, $optionMap) as $optionCode) {
                $key = $code . ':' . $optionCode;
                $optionCounts[$key] = ($optionCounts[$key] ?? 0) + 1;
            }
        }

        [$answered, $ignored] = self::collectQuestionCounts($answeredRows);

        return [$answered, $optionCounts];
    }

    private static function collectQuestionCounts(array $rows): array
    {
        $answered = [];
        $optionCounts = [];
        foreach ($rows as $row) {
            $code = strtoupper((string) ($row['question_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $count = (int) ($row['cnt'] ?? 0);
            $optionCode = strtoupper((string) ($row['option_code'] ?? self::NO_OPTION));
            if ($optionCode === '' || $optionCode === self::NO_OPTION) {
                $answered[$code] = ($answered[$code] ?? 0) + $count;
            } else {
                $key = $code . ':' . $optionCode;
                $optionCounts[$key] = ($optionCounts[$key] ?? 0) + $count;
            }
        }

        return [$answered, $optionCounts];
    }

    private static function buildQuestions(array $survey, array $answered, array $optionCounts): array
    {
        $questionMap = self::questionMap($survey);
        $usage = OptionQuotaService::usageMap();
        $questions = [];
        foreach ($questionMap as $code => $question) {
            $options = [];
            foreach ($question['options'] ?? [] as $option) {
                if (!is_array($option)) {
                    continue;
                }
                $optionCode = strtoupper((string) ($option['code'] ?? ''));
                if ($optionCode === '') {
                    continue;
                }
                $optionId = (int) ($option['db_id'] ?? 0);
                $quota = OptionQuotaService::normalizeQuotaValue($option['quota'] ?? null);
                $used = $usage[$optionId]['quota_used'] ?? 0;
                $options[] = [
                    'code' => $optionCode,
                    'label' => (string) ($option['label'] ?? ''),
                    'count' => $optionCounts[$code . ':' . $optionCode] ?? 0,
                    'quota' => $quota,
                    'quota_used' => $used,
                    'quota_remaining' => $quota !== null ? max(0, $quota - $used) : null,
                ];
            }

            $questions[] = [
                'question_code' => $code,
                'title' => (string) ($question['title'] ?? ''),
                'type' => (string) ($question['type'] ?? ''),
                'answered' => $answered[$code] ?? 0,
                'options' => $options,
            ];
        }

        return $questions;
    }

    private static function titleMap(array $survey): array
    {
        $map = [];
        foreach (self::questionMap($survey) as $code => $question) {
            $map[$code] = (string) ($question['title'] ?? '');
        }

        return $map;
    }

    private static function questionMap(array $survey): array
    {
        $snapshot = SurveyService::snapshotForSurvey(
            (int) $survey['id'],
            (int) ($survey['current_version_id'] ?? 0)
        );
        $map = AnswerValidator::questionMap($snapshot);

        return $map;
    }

    private static function optionCodeMap(int $surveyId): array
    {
        $rows = Db::table('options')
            ->join('questions', 'questions.id=options.question_id')
            ->where('questions.survey_id', $surveyId)
            ->field('options.id,options.code')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $code = strtoupper((string) ($row['code'] ?? ''));
            if ($code !== '') {
                $map[(string) $row['id']] = $code;
            }
        }

        return $map;
    }

    private static function extractOptionCodes(array $json, array $optionMap): array
    {
        $values = [];
        self::collectOptionValues($json, $values);
        $codes = [];
        foreach ($values as $value) {
            $text = trim((string) $value);
            if ($text === '') {
                continue;
            }
            $code = ctype_digit($text) ? ($optionMap[$text] ?? '') : $text;
            if ($code !== '') {
                $codes[strtoupper($code)] = true;
            }
        }

        return array_keys($codes);
    }

    private static function collectOptionValues(array $json, array &$values): void
    {
        foreach (['option_code', 'option_id', 'option_codes', 'option_ids'] as $key) {
            if (!array_key_exists($key, $json)) {
                continue;
            }
            $value = $json[$key];
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_scalar($item)) {
                        $values[] = (string) $item;
                    }
                }
            } elseif (is_scalar($value)) {
                $values[] = (string) $value;
            }
        }
        foreach (['items', 'rows'] as $key) {
            if (!is_array($json[$key] ?? null)) {
                continue;
            }
            foreach ($json[$key] as $item) {
                if (is_array($item)) {
                    self::collectOptionValues($item, $values);
                }
            }
        }
    }

    private static function incrementStat(
        int $surveyId,
        string $questionCode,
        string $optionCode,
        array $dimensions,
        string $now
    ): void {
        foreach ($dimensions as [$dimensionKey, $dimensionValue]) {
            $where = [
                'survey_id' => $surveyId,
                'question_code' => $questionCode,
                'option_code' => $optionCode,
                'dimension_key' => $dimensionKey,
                'dimension_value' => $dimensionValue,
            ];
            if (Db::table('survey_stats')->where($where)->find() === null) {
                Db::table('survey_stats')->insert($where + ['cnt' => 1, 'updated_at' => $now]);
                continue;
            }
            Db::table('survey_stats')->where($where)->setInc('cnt', 1);
        }
    }

    private static function recordDimensions(array $record): array
    {
        $dimensions = [[self::DIM_ALL, self::DIM_ALL]];
        $channelId = (int) ($record['channel_id'] ?? 0);
        if ($channelId > 0) {
            $dimensions[] = ['channel', (string) $channelId];
        }

        $region = json_decode((string) ($record['region_json'] ?? ''), true);
        if (!is_array($region)) {
            return $dimensions;
        }
        $values = [];
        self::collectRegionValues($region, $values);
        foreach (array_slice(array_unique($values), 0, 10) as $value) {
            $dimensions[] = ['region', $value];
        }

        return $dimensions;
    }

    private static function collectRegionValues(mixed $value, array &$values): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collectRegionValues($item, $values);
            }
            return;
        }
        if (!is_scalar($value)) {
            return;
        }
        $text = trim((string) $value);
        if ($text !== '' && !in_array($text, ['null', 'all'], true)) {
            $values[] = $text;
        }
    }

    private static function resolveChannel(int $surveyId, string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $row = Db::table('channels')
            ->where('survey_id', $surveyId)
            ->where('code', $value)
            ->field('id')
            ->find();

        return $row === null ? -1 : (int) $row['id'];
    }

    private static function normalizeDate(mixed $raw, bool $endOfDay): ?string
    {
        $value = trim((string) ($raw ?? ''));
        if ($value === '') {
            return null;
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            throw ApiException::validation('日期格式不合法');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    private static function formatAnswer(array $row): array
    {
        $code = strtoupper((string) ($row['question_code'] ?? ''));
        $json = json_decode((string) ($row['answer_json'] ?? ''), true);
        if (!is_array($json)) {
            $json = [];
        }

        if ((int) ($row['is_sensitive'] ?? 0) === 1) {
            $masked = (string) ($row['masked_text'] ?? '******');
            return [
                'question_code' => $code,
                'title' => '',
                'answer_text' => $masked,
                'answer_json' => ['masked' => $masked],
            ];
        }

        return [
            'question_code' => $code,
            'title' => '',
            'answer_text' => $row['answer_text'] ?? null,
            'answer_json' => $json,
        ];
    }
}
