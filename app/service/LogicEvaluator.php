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
        return self::run($snapshot, $answers);
    }

    /**
     * 在可见性结果上附带命中规则与动作轨迹，供管理端流程预览使用。
     */
    public static function preview(array $snapshot, array $answers = []): array
    {
        return self::run($snapshot, $answers);
    }

    private static function run(array $snapshot, array $answers = []): array
    {
        $questions = AnswerValidator::questionMap($snapshot);
        $questionCodes = array_keys($questions);
        $hiddenQuestions = [];
        $hiddenOptions = [];
        $disqualified = false;
        $matchedRules = [];

        $rules = $snapshot['logic'] ?? [];
        if (!is_array($rules)) {
            $rules = [];
        }
        $indexedRules = [];
        foreach (array_values($rules) as $index => $rule) {
            $indexedRules[] = ['index' => $index, 'rule' => $rule];
        }
        usort($indexedRules, static function (array $left, array $right): int {
            $leftRule = is_array($left['rule']) ? $left['rule'] : [];
            $rightRule = is_array($right['rule']) ? $right['rule'] : [];
            $leftPriority = (int) ($leftRule['priority'] ?? 100);
            $rightPriority = (int) ($rightRule['priority'] ?? 100);

            return ($leftPriority <=> $rightPriority) ?: ($left['index'] <=> $right['index']);
        });

        $answerMap = self::answerMap($answers);
        foreach ($indexedRules as $indexedRule) {
            $rule = $indexedRule['rule'];
            if (!is_array($rule) || !(bool) ($rule['enabled'] ?? true)) {
                continue;
            }

            $conditions = $rule['conditions'] ?? [];
            if (self::conditionLeaves($conditions) === 0) {
                continue;
            }
            $defaultMode = strtolower((string) ($rule['match'] ?? $rule['condition_operator'] ?? 'all'));
            if (!self::matches($conditions, $answerMap, $defaultMode)) {
                continue;
            }

            $matched = [
                'index' => (int) $indexedRule['index'],
                'label' => trim((string) ($rule['name'] ?? '')) !== ''
                    ? (string) $rule['name']
                    : '规则 #' . ((int) $indexedRule['index'] + 1),
                'priority' => (int) ($rule['priority'] ?? 100),
                'source_question_code' => strtoupper(trim((string) ($rule['source_question_code'] ?? ''))),
                'conditions' => $conditions,
                'actions' => [],
            ];
            $actions = $rule['actions'] ?? [];
            if (!is_array($actions)) {
                continue;
            }
            $indexedActions = [];
            foreach (array_values($actions) as $index => $action) {
                $indexedActions[] = ['index' => $index, 'action' => $action];
            }
            usort($indexedActions, static function (array $left, array $right): int {
                $leftAction = is_array($left['action']) ? $left['action'] : [];
                $rightAction = is_array($right['action']) ? $right['action'] : [];

                return (self::actionRank($leftAction) <=> self::actionRank($rightAction))
                    ?: ($left['index'] <=> $right['index']);
            });

            $shouldStop = false;
            foreach ($indexedActions as $indexedAction) {
                $action = $indexedAction['action'];
                if (!is_array($action)) {
                    continue;
                }

                $type = self::actionType($action);
                $targets = self::actionTargets($action);
                $source = self::sourceCode($rule, $action, $conditions);
                if ($matched['source_question_code'] === '' && $source !== '') {
                    $matched['source_question_code'] = $source;
                }
                if ($type !== '') {
                    $matched['actions'][] = [
                        'type' => $type,
                        'source_question_code' => $source,
                        'target_question_codes' => $targets['questions'],
                        'target_option_codes' => array_map(
                            static fn(array $option): string => $option['question_code'] . ':' . $option['option_code'],
                            $targets['options']
                        ),
                        'mode' => strtolower(trim((string) ($action['mode'] ?? ''))),
                    ];
                }

                if (in_array($type, ['jump', 'early_end', 'disqualified'], true)) {
                    $shouldStop = true;
                    if ($type === 'disqualified') {
                        $disqualified = true;
                    }

                    $mode = strtolower(trim((string) ($action['mode'] ?? '')));
                    if ($type === 'early_end' || $mode === 'early_end' || $type === 'disqualified' || $mode === 'disqualified') {
                        if ($type === 'disqualified' || $mode === 'disqualified') {
                            $disqualified = true;
                        }
                        self::hideAfter($questionCodes, $source, $hiddenQuestions);
                        continue;
                    }

                    $target = $targets['questions'][0] ?? '';
                    self::hideBetween($questionCodes, $source, $target, $hiddenQuestions);
                    continue;
                }

                if ($type === 'show_question') {
                    foreach ($targets['questions'] as $code) {
                        unset($hiddenQuestions[$code]);
                    }
                    continue;
                }
                if ($type === 'hide_question') {
                    foreach ($targets['questions'] as $code) {
                        $hiddenQuestions[$code] = true;
                    }
                    continue;
                }
                if ($type === 'show_option') {
                    foreach ($targets['options'] as $option) {
                        unset($hiddenOptions[$option['question_code'] . ':' . $option['option_code']]);
                    }
                    continue;
                }
                if ($type === 'hide_option') {
                    foreach ($targets['options'] as $option) {
                        $key = $option['question_code'] . ':' . $option['option_code'];
                        $hiddenOptions[$key] = $option;
                    }
                }
            }

            $matchedRules[] = $matched;
            if ($shouldStop) {
                break;
            }
        }

        $hiddenQuestionCodes = array_values(array_filter(
            array_keys($hiddenQuestions),
            static fn(string $code): bool => in_array($code, $questionCodes, true)
        ));
        $visibleQuestionCodes = array_values(array_diff($questionCodes, $hiddenQuestionCodes));
        $hiddenOptions = array_filter($hiddenOptions, static function (array $option) use ($questionCodes): bool {
            return in_array($option['question_code'], $questionCodes, true);
        });

        return [
            'visible_question_codes' => $visibleQuestionCodes,
            'hidden_question_codes' => $hiddenQuestionCodes,
            'hidden_option_codes' => array_values(array_keys($hiddenOptions)),
            'hidden_options' => array_values($hiddenOptions),
            'disqualified' => $disqualified,
            'matched_rules' => $matchedRules,
        ];
    }

    public static function hiddenQuestionCodes(array $snapshot, array $answers = []): array
    {
        return self::evaluate($snapshot, $answers)['hidden_question_codes'];
    }

    /**
     * 从待校验答案中移除被隐藏的题目与选项，保证隐藏内容不进入权威校验和后续统计。
     */
    public static function filterAnswers(array $answers, array $visibility): array
    {
        $hiddenQuestions = array_fill_keys($visibility['hidden_question_codes'] ?? [], true);
        $hiddenOptions = [];
        foreach ($visibility['hidden_option_codes'] ?? [] as $key) {
            $parts = explode(':', (string) $key, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $questionCode = strtoupper(trim($parts[0]));
            $optionCode = strtoupper(trim($parts[1]));
            if ($questionCode !== '' && $optionCode !== '') {
                $hiddenOptions[$questionCode][$optionCode] = true;
            }
        }

        $filtered = [];
        foreach ($answers as $answer) {
            if (!is_array($answer)) {
                $filtered[] = $answer;
                continue;
            }
            $code = strtoupper(trim((string) ($answer['question_code'] ?? '')));
            if ($code !== '' && isset($hiddenQuestions[$code])) {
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
            $questionHidden = $hiddenOptions[$code] ?? [];
            if ($questionHidden !== []) {
                foreach (['option_code', 'option_id'] as $key) {
                    if (isset($json[$key]) && isset($questionHidden[strtoupper(trim((string) $json[$key]))])) {
                        unset($json[$key]);
                    }
                }
                foreach (['option_codes', 'option_ids'] as $key) {
                    if (is_array($json[$key] ?? null)) {
                        $json[$key] = array_values(array_filter($json[$key], static function ($item) use ($questionHidden): bool {
                            return !isset($questionHidden[strtoupper(trim((string) $item))]);
                        }));
                    }
                }
                foreach (['items', 'rows'] as $key) {
                    if (!is_array($json[$key] ?? null)) {
                        continue;
                    }
                    foreach ($json[$key] as $itemIndex => $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        foreach (['option_code', 'option_id', 'option_codes', 'option_ids'] as $itemKey) {
                            if (isset($item[$itemKey]) && is_scalar($item[$itemKey])
                                && isset($questionHidden[strtoupper(trim((string) $item[$itemKey]))])) {
                                unset($json[$key][$itemIndex][$itemKey]);
                            } elseif (is_array($item[$itemKey] ?? null)) {
                                $json[$key][$itemIndex][$itemKey] = array_values(array_filter(
                                    $item[$itemKey],
                                    static function ($value) use ($questionHidden): bool {
                                        return !isset($questionHidden[strtoupper(trim((string) $value))]);
                                    }
                                ));
                            }
                        }
                    }
                }
                $answer['answer_json'] = $json;
            }
            $filtered[] = $answer;
        }

        return $filtered;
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

    private static function conditionLeaves(mixed $conditions): int
    {
        if (!is_array($conditions)) {
            return 0;
        }
        if (self::isConditionGroup($conditions)) {
            $count = 0;
            foreach (self::conditionItems($conditions) as $item) {
                $count += self::conditionLeaves($item);
            }

            return $count;
        }
        if (isset($conditions['question_code']) || isset($conditions['code'])) {
            return 1;
        }

        $count = 0;
        foreach ($conditions as $item) {
            if (is_array($item)) {
                $count += self::conditionLeaves($item);
            }
        }

        return $count;
    }

    private static function matches(mixed $conditions, array $answerMap, string $mode): bool
    {
        return self::matchGroup(self::normalizeGroup($conditions, $mode), $answerMap);
    }

    private static function matchGroup(array $group, array $answerMap): bool
    {
        $any = ($group['operator'] ?? 'AND') === 'OR';
        $processed = 0;
        foreach ($group['items'] ?? [] as $item) {
            if (self::isConditionGroup($item)) {
                $matched = self::matchGroup(self::normalizeGroup($item, $group['operator'] ?? 'AND'), $answerMap);
            } elseif (is_array($item)) {
                [$exists, $value] = self::conditionValue($item, $answerMap);
                $matched = self::matchCondition($item, $exists, $value);
            } else {
                continue;
            }

            $processed++;
            if ($any && $matched) {
                return true;
            }
            if (!$any && !$matched) {
                return false;
            }
        }

        return $processed > 0 && !$any;
    }

    private static function isConditionGroup(mixed $conditions): bool
    {
        if (!is_array($conditions)) {
            return false;
        }
        if (array_key_exists('items', $conditions)) {
            return true;
        }

        return array_key_exists('operator', $conditions)
            && !array_key_exists('question_code', $conditions)
            && !array_key_exists('code', $conditions);
    }

    private static function conditionItems(array $conditions): array
    {
        $items = $conditions['items'] ?? [];

        return is_array($items) ? array_values($items) : [];
    }

    private static function normalizeGroup(mixed $conditions, string $mode): array
    {
        if (self::isConditionGroup($conditions)) {
            $operator = strtoupper(trim((string) ($conditions['operator'] ?? 'AND')));

            return [
                'operator' => in_array($operator, ['OR', 'ANY'], true) ? 'OR' : 'AND',
                'items' => self::conditionItems($conditions),
            ];
        }

        return [
            'operator' => in_array(strtoupper(trim($mode)), ['OR', 'ANY'], true) ? 'OR' : 'AND',
            'items' => is_array($conditions) ? array_values($conditions) : [],
        ];
    }

    private static function conditionValue(array $condition, array $answerMap): array
    {
        $code = strtoupper(trim((string) ($condition['question_code'] ?? $condition['code'] ?? '')));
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
        $operator = strtolower(trim((string) ($condition['operator'] ?? $condition['op'] ?? 'eq')));
        $expected = $condition['value'] ?? $condition['expected'] ?? null;

        if ($operator === 'answered') {
            return $exists && !self::isEmpty($actual);
        }
        if ($operator === 'not_answered') {
            return !$exists || self::isEmpty($actual);
        }
        if ($operator === 'empty') {
            return self::isEmpty($actual);
        }
        if ($operator === 'not_empty') {
            return !self::isEmpty($actual);
        }
        if (!$exists) {
            return in_array($operator, [
                'not_selected', 'not_in', 'not_contains', 'neq', 'not_equals', '!=',
            ], true);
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
                return self::inList($actual, $expected);
            case 'not_in':
                return !self::inList($actual, $expected);
            case 'contains':
            case 'selected':
                return self::contains($actual, $expected);
            case 'not_contains':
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

    private static function inList(mixed $actual, mixed $expected): bool
    {
        $needles = self::scalarList($expected);
        if (is_array($actual)) {
            foreach ($actual as $item) {
                if (in_array(self::scalar($item), $needles, true)) {
                    return true;
                }
            }

            return false;
        }

        return in_array(self::scalar($actual), $needles, true);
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

    private static function actionType(array $action): string
    {
        $raw = strtolower(trim((string) ($action['type'] ?? '')));
        $compact = str_replace(['_', '-', ' '], '', $raw);

        return match ($compact) {
            'hidequestion', 'hide', '隐藏题目' => 'hide_question',
            'showquestion', 'show', '显示题目' => 'show_question',
            'hideoption', 'hideoptions', '隐藏选项' => 'hide_option',
            'showoption', 'showoptions', '显示选项' => 'show_option',
            'earlyend' => 'early_end',
            'disqualified' => 'disqualified',
            'jump' => 'jump',
            default => '',
        };
    }

    private static function actionRank(array $action): int
    {
        return match (self::actionType($action)) {
            'jump' => 0,
            'early_end', 'disqualified' => 1,
            'show_question', 'hide_question' => 2,
            'show_option', 'hide_option' => 3,
            default => 4,
        };
    }

    /**
     * @return array{questions: array<int, string>, options: array<int, array{question_code: string, option_code: string}>}
     */
    private static function actionTargets(array $action): array
    {
        $questions = [];
        foreach (['target_question_code', 'question_code', 'target'] as $key) {
            $code = strtoupper(trim((string) ($action[$key] ?? '')));
            if ($code !== '') {
                $questions[] = $code;
            }
        }
        foreach (['targets', 'target_question_codes'] as $key) {
            foreach (self::stringList($action[$key] ?? []) as $code) {
                $code = strtoupper($code);
                if ($code !== '') {
                    $questions[] = $code;
                }
            }
        }

        $options = [];
        foreach (($action['targets'] ?? []) as $target) {
            if (is_array($target) && isset($target['option_codes'])) {
                $questionCode = strtoupper(trim((string) ($target['question_code'] ?? ($questions[0] ?? ''))));
                foreach (self::stringList($target['option_codes']) as $optionCode) {
                    if ($questionCode !== '' && $optionCode !== '') {
                        $options[] = [
                            'question_code' => $questionCode,
                            'option_code' => strtoupper($optionCode),
                        ];
                    }
                }
            }
        }

        $optionQuestion = strtoupper(trim((string) ($action['question_code'] ?? ($questions[0] ?? ''))));
        foreach (['target_option_code', 'option_code'] as $key) {
            $code = strtoupper(trim((string) ($action[$key] ?? '')));
            if ($optionQuestion !== '' && $code !== '') {
                $options[] = ['question_code' => $optionQuestion, 'option_code' => $code];
            }
        }
        foreach (['option_codes', 'target_option_codes'] as $key) {
            foreach (self::stringList($action[$key] ?? []) as $code) {
                if ($optionQuestion !== '' && $code !== '') {
                    $options[] = [
                        'question_code' => $optionQuestion,
                        'option_code' => strtoupper($code),
                    ];
                }
            }
        }

        $uniqueQuestions = [];
        foreach ($questions as $code) {
            if (!in_array($code, $uniqueQuestions, true)) {
                $uniqueQuestions[] = $code;
            }
        }
        $uniqueOptions = [];
        foreach ($options as $option) {
            $key = $option['question_code'] . ':' . $option['option_code'];
            if (!isset($uniqueOptions[$key])) {
                $uniqueOptions[$key] = $option;
            }
        }

        return ['questions' => $uniqueQuestions, 'options' => array_values($uniqueOptions)];
    }

    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn($item): bool => is_string($item) || is_numeric($item)));
    }

    private static function sourceCode(array $rule, array $action, mixed $conditions): string
    {
        $source = trim((string) ($action['source_question_code'] ?? $rule['source_question_code'] ?? ''));
        if ($source !== '') {
            return strtoupper($source);
        }

        return strtoupper(self::firstConditionCode($conditions));
    }

    private static function firstConditionCode(mixed $conditions): string
    {
        if (!is_array($conditions)) {
            return '';
        }
        if (self::isConditionGroup($conditions)) {
            foreach (self::conditionItems($conditions) as $item) {
                $code = self::firstConditionCode($item);
                if ($code !== '') {
                    return $code;
                }
            }

            return '';
        }

        return trim((string) ($conditions['question_code'] ?? $conditions['code'] ?? ''));
    }

    /**
     * @param array<int, string> $questionCodes
     * @param array<string, true> $hidden
     */
    private static function hideBetween(array $questionCodes, string $source, string $target, array &$hidden): void
    {
        if ($target === '' || $source === '' || $target === $source) {
            return;
        }
        $sourceIndex = array_search($source, $questionCodes, true);
        $targetIndex = array_search($target, $questionCodes, true);
        if ($sourceIndex === false || $targetIndex === false || $targetIndex <= $sourceIndex + 1) {
            return;
        }
        for ($index = $sourceIndex + 1; $index < $targetIndex; $index++) {
            $hidden[$questionCodes[$index]] = true;
        }
    }

    /**
     * @param array<int, string> $questionCodes
     * @param array<string, true> $hidden
     */
    private static function hideAfter(array $questionCodes, string $source, array &$hidden): void
    {
        $sourceIndex = $source === '' ? -1 : array_search($source, $questionCodes, true);
        if ($sourceIndex === false) {
            return;
        }
        foreach (array_slice($questionCodes, $sourceIndex + 1) as $code) {
            $hidden[$code] = true;
        }
    }
}
