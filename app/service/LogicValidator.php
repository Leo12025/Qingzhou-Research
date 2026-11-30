<?php

declare(strict_types=1);

namespace app\service;

final class LogicValidator
{
    /**
     * @return array{errors: array<int, string>, warnings: array<int, string>, normalized_rules: array<int, array>}
     */
    public static function validate(array $draft): array
    {
        $errors = [];
        $warnings = [];
        $normalizedRules = [];

        $questions = self::questionMap($draft);
        $rules = $draft['logic'] ?? [];
        if (!is_array($rules)) {
            return [
                'errors' => ['logic 必须是数组'],
                'warnings' => [],
                'normalized_rules' => [],
            ];
        }

        $enabledCount = 0;
        $hiddenTargets = [];
        $jumpTargets = [];
        $jumpEdges = [];
        $flowEdges = [];
        $priorityTargets = [];

        $questionCodes = array_keys($questions);
        for ($i = 0, $count = count($questionCodes); $i < $count - 1; $i++) {
            $flowEdges[$questionCodes[$i]][] = $questionCodes[$i + 1];
        }

        foreach (array_values($rules) as $index => $rule) {
            $label = '规则 #' . ($index + 1);
            if (!is_array($rule)) {
                $errors[] = $label . ' 格式错误';
                continue;
            }

            $enabled = (bool) ($rule['enabled'] ?? true);
            if ($enabled) {
                $enabledCount++;
            }
            $priority = (int) ($rule['priority'] ?? 100);
            $mode = strtolower((string) ($rule['match'] ?? $rule['condition_operator'] ?? 'all'));
            $conditions = self::normalizeConditions($rule['conditions'] ?? [], $mode);
            $hasConditions = self::conditionLeafCount($conditions) > 0;
            if ($enabled && !$hasConditions) {
                $warnings[] = $label . ' 没有有效条件，规则不会执行';
            }
            $effective = $enabled && $hasConditions;

            foreach (self::conditionCodes($conditions) as $code) {
                if (!isset($questions[$code])) {
                    $errors[] = $label . ' 的条件题不存在：' . $code;
                }
            }

            $source = self::sourceCode($rule, $conditions);
            if ($source !== '' && !isset($questions[$source])) {
                $errors[] = $label . ' 的来源题不存在：' . $source;
            }

            $normalizedActions = [];
            foreach (array_values(is_array($rule['actions'] ?? null) ? $rule['actions'] : []) as $actionIndex => $action) {
                $actionLabel = $label . ' 动作 #' . ($actionIndex + 1);
                if (!is_array($action)) {
                    $errors[] = $actionLabel . ' 格式错误';
                    continue;
                }

                $type = self::actionType($action);
                $targets = self::actionTargets($action);
                $target = $targets['questions'][0] ?? '';
                $actionSource = trim((string) ($action['source_question_code'] ?? ''));
                $actionSource = $actionSource === '' ? $source : strtoupper($actionSource);
                if ($actionSource !== '' && !isset($questions[$actionSource])) {
                    $errors[] = $actionLabel . ' 的来源题不存在：' . $actionSource;
                }
                $jumpLike = in_array($type, ['jump', 'early_end', 'disqualified'], true);

                if ($jumpLike && $target === '') {
                    $errors[] = $actionLabel . ' 缺少跳转目标题';
                }
                if ($target !== '' && !isset($questions[$target]) && $type !== '') {
                    $errors[] = $actionLabel . ' 的目标题不存在：' . $target;
                }
                if ($jumpLike && $actionSource !== '' && $target === $actionSource) {
                    $errors[] = $actionLabel . ' 不能跳转到自身：' . $actionSource;
                }

                foreach ($targets['options'] as $option) {
                    if (!isset($questions[$option['question_code']])) {
                        $errors[] = $actionLabel . ' 的选项题不存在：' . $option['question_code'];
                        continue;
                    }
                    if (!isset($questions[$option['question_code']]['options'][$option['option_code']])) {
                        $errors[] = $actionLabel . ' 的选项不存在：'
                            . $option['question_code'] . ':' . $option['option_code'];
                    }
                }
                if (in_array($type, ['hide_option', 'show_option'], true) && $targets['options'] === []) {
                    $errors[] = $actionLabel . ' 缺少有效选项';
                }

                if ($effective) {
                    if ($type === 'hide_question' && $target !== '') {
                        $hiddenTargets[$target] = true;
                    }
                    if ($jumpLike && $target !== '' && isset($questions[$target])) {
                        $jumpEdges[$actionSource][] = $target;
                        if (!in_array($target, $flowEdges[$actionSource] ?? [], true)) {
                            $flowEdges[$actionSource][] = $target;
                        }
                    }
                    self::recordPriorityConflict($priorityTargets, $priority, $type, $targets);
                }

                $normalizedActions[] = [
                    'type' => $type,
                    'source_question_code' => $actionSource,
                    'target_question_code' => $target,
                    'option_codes' => array_values(array_map(
                        static fn(array $option): string => $option['option_code'],
                        $targets['options']
                    )),
                    'mode' => strtolower(trim((string) ($action['mode'] ?? ''))),
                ];
            }

            if ($effective) {
                foreach ($normalizedActions as $normalizedAction) {
                    if (
                        in_array((string) $normalizedAction['type'], ['jump', 'early_end', 'disqualified'], true)
                        && (string) $normalizedAction['target_question_code'] !== ''
                    ) {
                        $jumpTargets[] = [
                            'label' => $label,
                            'target' => (string) $normalizedAction['target_question_code'],
                        ];
                    }
                }
            }

            $normalizedRules[] = [
                'name' => isset($rule['name']) ? (string) $rule['name'] : null,
                'priority' => $priority,
                'enabled' => $enabled,
                'source_question_code' => $source,
                'conditions' => $conditions,
                'actions' => $normalizedActions,
            ];
        }

        foreach ($priorityTargets as $priority => $targets) {
            foreach ($targets as $key => $flags) {
                if (!empty($flags['hide']) && !empty($flags['show'])) {
                    $warnings[] = '优先级 ' . $priority . ' 对同一目标存在 hide/show 冲突：' . $key;
                }
            }
        }
        foreach ($jumpTargets as $jumpTarget) {
            if (isset($hiddenTargets[$jumpTarget['target']])) {
                $warnings[] = $jumpTarget['label'] . ' 跳转到已隐藏题目：' . $jumpTarget['target'];
            }
        }
        foreach (self::detectCycles($flowEdges) as $cycle) {
            $errors[] = 'jump 与默认流程形成环：' . implode(' -> ', $cycle);
        }
        if ($enabledCount === 0) {
            $warnings[] = '启用规则数为 0';
        }

        $alternateIncoming = [];
        foreach ($jumpEdges as $source => $targets) {
            foreach ($targets as $target) {
                $alternateIncoming[$target][] = $source;
            }
        }
        $bypassed = [];
        foreach ($jumpEdges as $source => $targets) {
            $sourceIndex = array_search((string) $source, $questionCodes, true);
            if ($sourceIndex === false) {
                continue;
            }
            foreach ($targets as $target) {
                $targetIndex = array_search((string) $target, $questionCodes, true);
                if ($targetIndex === false || $targetIndex <= $sourceIndex + 1) {
                    continue;
                }
                for ($index = $sourceIndex + 1; $index < $targetIndex; $index++) {
                    $skipped = $questionCodes[$index];
                    if (isset($alternateIncoming[$skipped])) {
                        continue;
                    }
                    $bypassed[$skipped] = true;
                }
            }
        }

        $reachable = [];
        $start = $questionCodes[0] ?? '';
        if ($start !== '') {
            $queue = [$start];
            $reachable[$start] = true;
            while ($queue !== []) {
                $current = array_shift($queue);
                foreach ($flowEdges[$current] ?? [] as $next) {
                    if (isset($reachable[$next]) || isset($bypassed[$next])) {
                        continue;
                    }
                    $reachable[$next] = true;
                    $queue[] = $next;
                }
            }
        }
        $unreachable = array_values(array_diff($questionCodes, array_keys($reachable)));
        if ($unreachable !== []) {
            $warnings[] = '跳转可能绕过题目：' . implode('、', $unreachable);
        }

        return [
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'normalized_rules' => $normalizedRules,
            'path_analysis' => [
                'reachable_question_codes' => array_keys($reachable),
                'unreachable_question_codes' => $unreachable,
                'jump_edges' => $jumpEdges,
                'hide_targets' => array_keys($hiddenTargets),
            ],
        ];
    }

    /**
     * @return array<string, array{options: array<string, true>, index: int}>
     */
    private static function questionMap(array $draft): array
    {
        $map = [];
        $index = 0;
        foreach ($draft['groups'] ?? [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group['questions'] ?? [] as $question) {
                if (!is_array($question)) {
                    continue;
                }
                $code = strtoupper(trim((string) ($question['code'] ?? '')));
                if ($code === '') {
                    continue;
                }
                $options = [];
                foreach ($question['options'] ?? [] as $option) {
                    if (is_array($option)) {
                        $optionCode = strtoupper(trim((string) ($option['code'] ?? '')));
                        if ($optionCode !== '') {
                            $options[$optionCode] = true;
                        }
                    }
                }
                $map[$code] = ['options' => $options, 'index' => $index++];
            }
        }

        return $map;
    }

    private static function normalizeConditions(mixed $conditions, string $mode): array
    {
        if (self::isConditionGroup($conditions)) {
            $operator = strtoupper(trim((string) ($conditions['operator'] ?? 'AND')));
            $items = [];
            foreach (self::conditionItems($conditions) as $item) {
                $items[] = self::normalizeConditionNode($item, $operator);
            }

            return [
                'operator' => in_array($operator, ['OR', 'ANY'], true) ? 'OR' : 'AND',
                'items' => $items,
            ];
        }

        $items = [];
        foreach (is_array($conditions) ? array_values($conditions) : [] as $item) {
            $items[] = self::normalizeConditionNode($item, $mode);
        }

        return [
            'operator' => in_array(strtoupper(trim($mode)), ['OR', 'ANY'], true) ? 'OR' : 'AND',
            'items' => $items,
        ];
    }

    private static function normalizeConditionNode(mixed $item, string $parentOperator): array
    {
        if (self::isConditionGroup($item)) {
            return self::normalizeConditions($item, $parentOperator);
        }
        if (!is_array($item)) {
            return ['question_code' => '', 'operator' => 'eq', 'value' => null];
        }

        $operator = strtolower(trim((string) ($item['operator'] ?? $item['op'] ?? 'eq')));

        return [
            'question_code' => strtoupper(trim((string) ($item['question_code'] ?? $item['code'] ?? ''))),
            'operator' => $operator,
            'value' => $item['value'] ?? $item['expected'] ?? null,
        ];
    }

    private static function conditionLeafCount(array $group): int
    {
        $count = 0;
        foreach ($group['items'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['items'])) {
                $count += self::conditionLeafCount($item);
                continue;
            }
            if (trim((string) ($item['question_code'] ?? '')) !== '') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<int, string>
     */
    private static function conditionCodes(array $group): array
    {
        $codes = [];
        foreach ($group['items'] ?? [] as $item) {
            if (is_array($item) && isset($item['items'])) {
                $codes = array_merge($codes, self::conditionCodes($item));
                continue;
            }
            $code = strtoupper(trim((string) (is_array($item) ? ($item['question_code'] ?? '') : '')));
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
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
                $code = strtoupper(trim($code));
                if ($code !== '') {
                    $questions[] = $code;
                }
            }
        }

        $optionQuestion = strtoupper(trim((string) ($action['question_code'] ?? ($questions[0] ?? ''))));
        $options = [];
        foreach (is_array($action['targets'] ?? null) ? $action['targets'] : [] as $target) {
            if (!is_array($target) || !isset($target['option_codes'])) {
                continue;
            }
            $questionCode = strtoupper(trim((string) ($target['question_code'] ?? $optionQuestion)));
            foreach (self::stringList($target['option_codes']) as $optionCode) {
                if ($questionCode !== '' && $optionCode !== '') {
                    $options[] = [
                        'question_code' => $questionCode,
                        'option_code' => strtoupper($optionCode),
                    ];
                }
            }
        }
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

    private static function sourceCode(array $rule, array $conditions): string
    {
        $source = trim((string) ($rule['source_question_code'] ?? ''));
        if ($source !== '') {
            return strtoupper($source);
        }

        return strtoupper(self::firstConditionCode($conditions));
    }

    private static function firstConditionCode(array $group): string
    {
        foreach ($group['items'] ?? [] as $item) {
            if (is_array($item) && isset($item['items'])) {
                $code = self::firstConditionCode($item);
                if ($code !== '') {
                    return $code;
                }
                continue;
            }
            $code = strtoupper(trim((string) (is_array($item) ? ($item['question_code'] ?? '') : '')));
            if ($code !== '') {
                return $code;
            }
        }

        return '';
    }

    private static function recordPriorityConflict(array &$priorityTargets, int $priority, string $type, array $targets): void
    {
        if (!in_array($type, ['hide_question', 'show_question', 'hide_option', 'show_option'], true)) {
            return;
        }
        $flag = str_starts_with($type, 'hide') ? 'hide' : 'show';
        $keys = [];
        foreach ($targets['questions'] as $code) {
            $keys[] = 'Q:' . $code;
        }
        foreach ($targets['options'] as $option) {
            $keys[] = 'O:' . $option['question_code'] . ':' . $option['option_code'];
        }
        foreach (array_unique($keys) as $key) {
            $priorityTargets[$priority][$key][$flag] = true;
        }
    }

    /**
     * @param array<string, array<int, string>> $edges
     * @return array<int, array<int, string>>
     */
    private static function detectCycles(array $edges): array
    {
        $state = [];
        $stack = [];
        $cycles = [];
        $seen = [];

        $visit = function (string $node) use (&$visit, &$state, &$stack, &$cycles, &$seen, $edges): void {
            $state[$node] = 1;
            $stack[] = $node;
            foreach ($edges[$node] ?? [] as $next) {
                if (!isset($state[$next])) {
                    $visit($next);
                    continue;
                }
                if ($state[$next] !== 1) {
                    continue;
                }
                $position = array_search($next, $stack, true);
                $cycle = $position === false ? [$next] : array_slice($stack, $position);
                $cycle[] = $next;
                if (count($cycle) === 2 && $cycle[0] === $cycle[1]) {
                    continue;
                }
                $key = implode('->', $cycle);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $cycles[] = $cycle;
                }
            }
            array_pop($stack);
            $state[$node] = 2;
        };

        foreach (array_keys($edges) as $node) {
            if (!isset($state[$node])) {
                $visit((string) $node);
            }
        }

        return $cycles;
    }
}
