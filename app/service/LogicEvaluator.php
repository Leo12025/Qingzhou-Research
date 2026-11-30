<?php

declare(strict_types=1);

namespace app\service;

final class LogicEvaluator
{
    /**
     * 按 logic 规则计算题目/选项可见性。未知结构一律宽松忽略。
     */
    public static function evaluate(array $snapshot, array $answers = []): array
    {
        $questions = AnswerValidator::questionMap($snapshot);
        $questionCodes = array_keys($questions);
        $hiddenQuestions = [];
        $hiddenOptions = [];

        $rules = $snapshot['logic'] ?? [];
        if (!is_array($rules)) {
            $rules = [];
        }
        usort($rules, static function ($left, $right): int {
            $leftPriority = is_array($left) ? (int) ($left['priority'] ?? 100) : 100;
            $rightPriority = is_array($right) ? (int) ($right['priority'] ?? 100) : 100;
            return $leftPriority <=> $rightPriority;
        });

        $answerMap = self::answerMap($answers);
        foreach ($rules as $rule) {
            if (!is_array($rule) || !(bool) ($rule['enabled'] ?? true)) {
                continue;
            }

            $conditions = $rule['conditions'] ?? [];
            if (!is_array($conditions) || $conditions === []) {
                continue;
            }
            $mode = strtolower((string) ($rule['match'] ?? $rule['condition_operator'] ?? 'all'));
            if (!self::matches($conditions, $answerMap, $mode)) {
                continue;
            }

            $actions = $rule['actions'] ?? [];
            if (!is_array($actions)) {
                continue;
            }
            foreach ($actions as $action) {
                if (!is_array($action)) {
                    continue;
                }

                $type = strtolower(trim((string) ($action['type'] ?? '')));
                $targetQuestion = strtoupper(trim((string) ($action['target_question_code'] ?? '')));
                $targetOption = strtoupper(trim((string) ($action['target_option_code'] ?? '')));

                if ($targetQuestion === '') {
                    continue;
                }

                if (in_array($type, ['hide_question', 'hide', '隐藏题目'], true)) {
                    if ($targetOption === '') {
                        $hiddenQuestions[$targetQuestion] = true;
                    }
                    continue;
                }
                if (in_array($type, ['show_question', '显示题目'], true)) {
                    unset($hiddenQuestions[$targetQuestion]);
                    continue;
                }
                if ($targetOption === '') {
                    continue;
                }
                $key = $targetQuestion . ':' . $targetOption;
                if (in_array($type, ['hide_option', '隐藏选项'], true)) {
                    $hiddenOptions[$key] = [
                        'question_code' => $targetQuestion,
                        'option_code' => $targetOption,
                    ];
                    continue;
                }
                if (in_array($type, ['show_option', '显示选项'], true)) {
                    unset($hiddenOptions[$key]);
                }
            }
        }

        $hiddenQuestionCodes = array_values(array_keys($hiddenQuestions));
        $visibleQuestionCodes = array_values(array_diff($questionCodes, $hiddenQuestionCodes));

        return [
            'visible_question_codes' => $visibleQuestionCodes,
            'hidden_question_codes' => $hiddenQuestionCodes,
            'hidden_option_codes' => array_values(array_keys($hiddenOptions)),
            'hidden_options' => array_values($hiddenOptions),
        ];
    }

    public static function hiddenQuestionCodes(array $snapshot, array $answers = []): array
    {
        return self::evaluate($snapshot, $answers)['hidden_question_codes'];
    }

    private static function answerMap(array $answers): array
    {
        $map = [];
        foreach ($answers as $answer) {
            if (!is_array($answer)) {
                continue;
            }
            $code = strtoupper(trim((string) ($answer['question_code'] ?? '')));
            if ($code === '') {
                continue;
            }

            $json = $answer['answer_json'] ?? [];
            if (is_string($json)) {
                $decoded = json_decode($json, true);
                $json = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($json)) {
                $json = [];
            }

            $map[$code] = [
                'answer_json' => $json,
                'answer_text' => $answer['answer_text'] ?? null,
            ];
        }

        return $map;
    }

    private static function matches(array $conditions, array $answerMap, string $mode): bool
    {
        $any = in_array($mode, ['any', 'or'], true);
        $processed = 0;
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $processed++;
            [$exists, $value] = self::conditionValue($condition, $answerMap);
            $matched = self::matchCondition($condition, $exists, $value);
            if ($any && $matched) {
                return true;
            }
            if (!$any && !$matched) {
                return false;
            }
        }

        return $processed > 0 && !$any;
    }

    private static function conditionValue(array $condition, array $answerMap): array
    {
        $code = strtoupper(trim((string) ($condition['question_code'] ?? '')));
        if ($code === '' || !isset($answerMap[$code])) {
            return [false, null];
        }

        $answer = $answerMap[$code];
        $json = $answer['answer_json'];
        $field = strtolower(trim((string) ($condition['field'] ?? '')));
        if ($field !== '' && array_key_exists($field, $json)) {
            return [true, $json[$field]];
        }

        foreach (['value', 'option_code', 'option_id', 'option_codes', 'option_ids',
            'text', 'plain', 'date', 'datetime', 'time'] as $key) {
            if (array_key_exists($key, $json)) {
                return [true, $json[$key]];
            }
        }

        return [true, $answer['answer_text']];
    }

    private static function matchCondition(array $condition, bool $exists, mixed $actual): bool
    {
        $operator = strtolower(trim((string) ($condition['operator'] ?? 'eq')));
        $expected = $condition['value'] ?? null;

        if ($operator === 'empty') {
            return self::isEmpty($actual);
        }
        if ($operator === 'not_empty') {
            return !self::isEmpty($actual);
        }
        if (!$exists) {
            return in_array($operator, ['not_selected', 'not_in', 'neq', '!='], true);
        }

        switch ($operator) {
            case 'eq':
            case 'equals':
            case '=':
                return self::equals($actual, $expected);
            case 'neq':
            case 'not_equals':
            case '!=':
                return !self::equals($actual, $expected);
            case 'in':
                return in_array(self::scalar($actual), self::scalarList($expected), true);
            case 'not_in':
                return !in_array(self::scalar($actual), self::scalarList($expected), true);
            case 'contains':
                return self::contains($actual, $expected);
            case 'not_contains':
                return !self::contains($actual, $expected);
            case 'selected':
                return self::contains($actual, $expected);
            case 'not_selected':
                return !self::contains($actual, $expected);
            case 'gt':
                return self::number($actual) > self::number($expected);
            case 'gte':
                return self::number($actual) >= self::number($expected);
            case 'lt':
                return self::number($actual) < self::number($expected);
            case 'lte':
                return self::number($actual) <= self::number($expected);
            default:
                return false;
        }
    }

    private static function equals(mixed $left, mixed $right): bool
    {
        if (is_array($left) && is_array($right)) {
            return $left == $right;
        }
        if (is_array($left) || is_array($right)) {
            return self::contains($left, $right);
        }

        return (string) $left === (string) $right;
    }

    private static function contains(mixed $haystack, mixed $needle): bool
    {
        if (is_array($haystack)) {
            foreach ($haystack as $item) {
                if (self::equals($item, $needle)) {
                    return true;
                }
            }
            return false;
        }
        if (is_array($needle)) {
            foreach ($needle as $item) {
                if (self::equals($haystack, $item)) {
                    return true;
                }
            }
            return false;
        }

        return str_contains((string) $haystack, (string) $needle);
    }

    private static function scalar(mixed $value): string
    {
        if (is_array($value)) {
            return (string) ($value[0] ?? '');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    private static function scalarList(mixed $value): array
    {
        if (!is_array($value)) {
            return [self::scalar($value)];
        }

        return array_map(static fn(mixed $item): string => self::scalar($item), $value);
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === false || $value === '' || $value === [];
    }
}
