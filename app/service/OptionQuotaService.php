<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class OptionQuotaService
{
    public const QUOTA_TYPES = ['single_choice', 'multiple_choice', 'dropdown', 'list', 'image_choice'];

    public static function supports(string $type): bool
    {
        return in_array($type, self::QUOTA_TYPES, true);
    }

    public static function normalizeQuotaValue(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        if (is_bool($value) || !is_scalar($value) || !is_numeric($value)) {
            return null;
        }
        $quota = (int) $value;

        return $quota > 0 ? $quota : null;
    }

    /**
     * 从已发布快照解析本次答卷占用的选项名额，按选项 ID 排序后原子扣减。
     * 调用方必须处于数据库事务中；扣减失败由事务回滚。
     */
    public static function reserve(array $snapshot, array $validated): void
    {
        $questions = AnswerValidator::questionMap($snapshot);
        $targets = [];
        foreach ($validated as $answer) {
            $code = strtoupper(trim((string) ($answer['question_code'] ?? '')));
            $question = $questions[$code] ?? null;
            if ($question === null || !self::supports((string) ($question['type'] ?? ''))) {
                continue;
            }
            $json = is_array($answer['answer_json'] ?? null) ? $answer['answer_json'] : [];
            $optionMap = self::optionMap($question);
            foreach (self::selectedValues((string) $question['type'], $json) as $selected) {
                $option = self::resolveOption($optionMap, $selected);
                if ($option === null || ($quota = self::normalizeQuotaValue($option['quota'] ?? null)) === null) {
                    continue;
                }
                $optionId = (int) ($option['db_id'] ?? 0);
                if ($optionId <= 0) {
                    throw ApiException::validation('题目缺少选项 ID，请重新发布问卷');
                }
                $targets[$optionId] = [
                    'id' => $optionId,
                    'quota' => $quota,
                    'label' => (string) ($option['label'] ?? $option['code'] ?? ''),
                    'question_code' => $code,
                ];
            }
        }

        ksort($targets, SORT_NUMERIC);
        foreach ($targets as $target) {
            $affected = (int) Db::execute(
                'UPDATE `options` SET `quota_used` = `quota_used` + 1 WHERE `id` = ? AND `quota_used` < ?',
                [$target['id'], $target['quota']]
            );
            if ($affected < 1) {
                throw ApiException::of(
                    'OPTION_QUOTA_EXCEEDED',
                    '选项「' . $target['label'] . '」名额已满，请选择其他选项',
                    409,
                    [$target['question_code'] => ['选项「' . $target['label'] . '」名额已满']]
                );
            }
        }
    }

    /**
     * 为快照中的选项补充配额、已占用和剩余名额，供答题端与统计展示。
     */
    public static function decorate(array &$snapshot): void
    {
        $usage = self::usageMap();
        foreach ($snapshot['groups'] ?? [] as $groupIndex => $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group['questions'] ?? [] as $questionIndex => $question) {
                if (!is_array($question) || !self::supports((string) ($question['type'] ?? ''))) {
                    continue;
                }
                foreach ($question['options'] ?? [] as $optionIndex => $option) {
                    if (!is_array($option)) {
                        continue;
                    }
                    $quota = self::normalizeQuotaValue($option['quota'] ?? null);
                    $optionId = (int) ($option['db_id'] ?? 0);
                    $used = $usage[$optionId]['quota_used'] ?? 0;
                    $option['quota'] = $quota;
                    $option['quota_used'] = $used;
                    $option['quota_remaining'] = $quota !== null ? max(0, $quota - $used) : null;
                    $snapshot['groups'][$groupIndex]['questions'][$questionIndex]['options'][$optionIndex] = $option;
                }
            }
        }
    }

    /**
     * @param ?array<int> $optionIds
     * @return array<int, array{quota: ?int, quota_used: int}>
     */
    public static function usageMap(?array $optionIds = null): array
    {
        if ($optionIds === []) {
            return [];
        }
        $query = Db::table('options')->field('id,quota,quota_used');
        if ($optionIds !== null) {
            $query->whereIn('id', $optionIds);
        }
        $rows = $query->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = [
                'quota' => self::normalizeQuotaValue($row['quota'] ?? null),
                'quota_used' => (int) ($row['quota_used'] ?? 0),
            ];
        }

        return $map;
    }

    /**
     * 已有答卷的选项首次启用配额时，按历史有效答卷回填已占用名额。
     *
     * @param array<int> $optionIds
     */
    public static function backfillUsed(array $optionIds, int $surveyId): void
    {
        $optionIds = array_values(array_unique(array_filter(array_map('intval', $optionIds))));
        if ($optionIds === [] || $surveyId <= 0) {
            return;
        }

        $optionRows = Db::table('options')
            ->whereIn('id', $optionIds)
            ->field('id,question_id,code')
            ->select()
            ->toArray();
        $optionMap = [];
        foreach ($optionRows as $row) {
            $optionMap[(int) $row['question_id'] . ':' . strtoupper((string) $row['code'])] = (int) $row['id'];
            $optionMap[(int) $row['question_id'] . ':' . (string) $row['id']] = (int) $row['id'];
        }
        if ($optionMap === []) {
            return;
        }

        $rows = Db::table('answers')
            ->where('survey_id', $surveyId)
            ->where('record_id', '>', 0)
            ->whereIn('question_type', self::QUOTA_TYPES)
            ->field('question_id,question_type,answer_json')
            ->select()
            ->toArray();
        $counts = [];
        foreach ($rows as $row) {
            $questionId = (int) $row['question_id'];
            $json = json_decode((string) ($row['answer_json'] ?? ''), true);
            if (!is_array($json)) {
                continue;
            }
            $seen = [];
            foreach (self::selectedValues((string) $row['question_type'], $json) as $selected) {
                $key = strtoupper(trim((string) $selected));
                $optionId = $optionMap[$questionId . ':' . $key] ?? null;
                if ($optionId !== null && in_array($optionId, $optionIds, true) && !isset($seen[$optionId])) {
                    $seen[$optionId] = true;
                    $counts[$optionId] = ($counts[$optionId] ?? 0) + 1;
                }
            }
        }
        foreach ($counts as $optionId => $count) {
            Db::table('options')->where('id', $optionId)->update(['quota_used' => $count]);
        }
    }

    private static function optionMap(array $question): array
    {
        $map = [];
        foreach ($question['options'] ?? [] as $option) {
            if (!is_array($option)) {
                continue;
            }
            $code = strtoupper(trim((string) ($option['code'] ?? '')));
            $dbId = trim((string) ($option['db_id'] ?? ''));
            if ($code !== '') {
                $map[$code] = $option;
            }
            if ($dbId !== '' && $dbId !== '0') {
                $map[$dbId] = $option;
            }
        }

        return $map;
    }

    private static function resolveOption(array $optionMap, mixed $selected): ?array
    {
        $key = strtoupper(trim((string) $selected));

        return $optionMap[$key] ?? null;
    }

    private static function selectedValues(string $type, array $json): array
    {
        if (in_array($type, ['single_choice', 'dropdown', 'image_choice'], true)) {
            $value = $json['option_code'] ?? $json['option_id'] ?? '';

            return $value === '' ? [] : [(string) $value];
        }
        if (in_array($type, ['multiple_choice', 'list'], true)) {
            $values = $json['option_codes'] ?? $json['option_ids'] ?? [];

            return is_array($values) ? array_values($values) : [];
        }

        return [];
    }
}
