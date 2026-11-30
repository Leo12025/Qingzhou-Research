<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class SurveyStatsService
{
    public static function stats(int $surveyId, int $userId, int $teamId): array
    {
        $survey = self::survey($surveyId, $teamId);

        $responseRow = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('COUNT(*) AS cnt')
            ->find();
        $responseCount = (int) ($responseRow['cnt'] ?? 0);

        $sessionRow = Db::table('answer_sessions')
            ->join('surveys', 'surveys.id=answer_sessions.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at')
            ->field('COUNT(*) AS cnt')
            ->find();
        $sessionCount = (int) ($sessionRow['cnt'] ?? 0);

        $durationRow = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('AVG(answer_records.duration_sec) AS avg_duration')
            ->find();
        $avgDuration = (int) round((float) ($durationRow['avg_duration'] ?? 0));

        $trendRows = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('DATE(answer_records.submitted_at) AS date,COUNT(*) AS count')
            ->group('DATE(answer_records.submitted_at)')
            ->order('date', 'asc')
            ->select()
            ->toArray();
        $trend = array_map(static function (array $row): array {
            return [
                'date' => (string) $row['date'],
                'count' => (int) $row['count'],
            ];
        }, $trendRows);

        $answeredRows = Db::table('answers')
            ->join('answer_records', 'answer_records.id=answers.record_id')
            ->join('surveys', 'surveys.id=answers.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('answers.question_code,COUNT(*) AS cnt')
            ->group('answers.question_code')
            ->select()
            ->toArray();
        $answered = [];
        foreach ($answeredRows as $row) {
            $answered[strtoupper((string) $row['question_code'])] = (int) ($row['cnt'] ?? 0);
        }

        $optionRows = Db::table('answer_options')
            ->join('answers', 'answers.id=answer_options.answer_id')
            ->join('answer_records', 'answer_records.id=answers.record_id')
            ->join('options', 'options.id=answer_options.option_id')
            ->join('surveys', 'surveys.id=answers.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at')
            ->where('answer_records.status', 'valid')
            ->field('answers.question_code,options.code AS option_code,COUNT(*) AS cnt')
            ->group('answers.question_code,options.code')
            ->select()
            ->toArray();
        $optionCounts = [];
        foreach ($optionRows as $row) {
            $key = strtoupper((string) $row['question_code']) . ':' . strtoupper((string) $row['option_code']);
            $optionCounts[$key] = (int) ($row['cnt'] ?? 0);
        }

        $questionMap = self::questionMap($survey);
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
                $options[] = [
                    'code' => $optionCode,
                    'label' => (string) ($option['label'] ?? ''),
                    'count' => $optionCounts[$code . ':' . $optionCode] ?? 0,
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

        return [
            'overview' => [
                'response_count' => $responseCount,
                'completion_rate' => $sessionCount > 0
                    ? round($responseCount / $sessionCount * 100, 2)
                    : 0.0,
                'avg_duration_sec' => $avgDuration,
            ],
            'questions' => $questions,
            'trend' => $trend,
        ];
    }

    public static function responses(int $surveyId, int $userId, int $teamId, array $query): array
    {
        $survey = self::survey($surveyId, $teamId);

        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));

        $recordsQuery = Db::table('answer_records')
            ->join('surveys', 'surveys.id=answer_records.survey_id')
            ->where('surveys.team_id', $teamId)
            ->where('surveys.id', $surveyId)
            ->whereNull('surveys.deleted_at');
        $total = (clone $recordsQuery)->count();
        $records = $recordsQuery
            ->field('answer_records.*')
            ->order('answer_records.submitted_at', 'desc')
            ->order('answer_records.id', 'desc')
            ->page($page, $perPage)
            ->select()
            ->toArray();

        $answersByRecord = [];
        $recordIds = array_map(static fn(array $row): int => (int) $row['id'], $records);
        if ($recordIds !== []) {
            $answerRows = Db::table('answers')
                ->join('answer_records', 'answer_records.id=answers.record_id')
                ->join('surveys', 'surveys.id=answers.survey_id')
                ->where('surveys.team_id', $teamId)
                ->where('surveys.id', $surveyId)
                ->whereNull('surveys.deleted_at')
                ->whereIn('answers.record_id', $recordIds)
                ->field('answers.*')
                ->order('answers.id', 'asc')
                ->select()
                ->toArray();

            foreach ($answerRows as $row) {
                $recordId = (int) ($row['record_id'] ?? 0);
                $answersByRecord[$recordId][] = self::formatAnswer($row);
            }
        }

        $questionMap = self::questionMap($survey);
        $titleMap = [];
        foreach ($questionMap as $code => $question) {
            $titleMap[$code] = (string) ($question['title'] ?? '');
        }

        $items = array_map(static function (array $row) use ($answersByRecord, $titleMap): array {
            $recordId = (int) $row['id'];
            $answers = $answersByRecord[$recordId] ?? [];
            foreach ($answers as &$answer) {
                $answer['title'] = $titleMap[$answer['question_code']] ?? '';
            }
            unset($answer);

            return [
                'id' => $recordId,
                'submitted_at' => $row['submitted_at'] ?? null,
                'duration_sec' => (int) ($row['duration_sec'] ?? 0),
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

    private static function survey(int $surveyId, int $teamId): array
    {
        $row = Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function questionMap(array $survey): array
    {
        $snapshot = SurveyService::snapshotForSurvey(
            (int) $survey['id'],
            (int) ($survey['current_version_id'] ?? 0)
        );
        $map = AnswerValidator::questionMap($snapshot);
        if ($map !== []) {
            return $map;
        }

        $rows = Db::table('questions')
            ->where('survey_id', (int) $survey['id'])
            ->whereNull('deleted_at')
            ->field('code,title,type')
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $code = strtoupper((string) ($row['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $map[$code] = [
                'code' => $code,
                'title' => (string) ($row['title'] ?? ''),
                'type' => (string) ($row['type'] ?? ''),
                'options' => [],
            ];
        }

        return $map;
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
