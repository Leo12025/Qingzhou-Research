<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;

final class DraftValidator
{
    private const SURVEY_TYPES = ['survey', 'form', 'exam', 'vote'];

    private const VALIDATION_RULE_TYPES = [
        'required' => '本题为必答',
        'min' => '数值小于最小值',
        'max' => '数值大于最大值',
        'min_length' => '输入内容过短',
        'max_length' => '输入内容过长',
        'pattern' => '输入格式不正确',
        'date_after' => '日期不能早于限定时间',
        'date_before' => '日期不能晚于限定时间',
    ];

    public static function normalize(array $draft): array
    {
        $errors = [];
        $title = trim(HtmlSanitizer::clean(isset($draft['title']) ? (string) $draft['title'] : ''));
        if ($title === '') {
            $errors['title'][] = '问卷标题不能为空';
        }

        $type = (string) ($draft['type'] ?? 'survey');
        if (!in_array($type, self::SURVEY_TYPES, true)) {
            $errors['type'][] = '问卷类型只能是 survey/form/exam/vote';
        }

        $description = isset($draft['description']) ? trim(HtmlSanitizer::clean((string) $draft['description'])) : null;
        $rawGroups = $draft['groups'] ?? [];
        if (!is_array($rawGroups)) {
            $errors['groups'][] = 'groups 必须是数组';
            $rawGroups = [];
        }

        $questionCodes = [];
        $groups = [];
        $questionNo = 0;

        foreach ($rawGroups as $groupIndex => $rawGroup) {
            if (!is_array($rawGroup)) {
                $errors['groups'][] = '第 ' . ($groupIndex + 1) . ' 个分组格式错误';
                continue;
            }

            $rawQuestions = $rawGroup['questions'] ?? [];
            if (!is_array($rawQuestions)) {
                $errors['groups'][] = '分组 questions 必须是数组';
                $rawQuestions = [];
            }

            $questions = [];
            foreach ($rawQuestions as $questionIndex => $rawQuestion) {
                if (!is_array($rawQuestion)) {
                    $errors['groups'][] = '第 ' . ($groupIndex + 1) . ' 个分组的第 ' . ($questionIndex + 1) . ' 题格式错误';
                    continue;
                }

                $questionNo++;
                $questionType = (string) ($rawQuestion['type'] ?? 'text');
                QuestionTypeRegistry::assertSupported($questionType, 'questions.' . $questionNo . '.type');

                $code = strtoupper(trim((string) ($rawQuestion['code'] ?? ('Q' . $questionNo))));
                if ($code === '') {
                    $errors['questions'][] = '第 ' . $questionNo . ' 题缺少 code';
                }
                if (isset($questionCodes[$code])) {
                    $errors['questions'][] = '题目 code 重复：' . $code;
                }
                $questionCodes[$code] = true;

                $rawOptions = $rawQuestion['options'] ?? [];
                if (!is_array($rawOptions)) {
                    $errors['questions'][] = $code . ' 的 options 必须是数组';
                    $rawOptions = [];
                }

                $optionCodes = [];
                $options = [];
                foreach ($rawOptions as $optionIndex => $rawOption) {
                    if (!is_array($rawOption)) {
                        $errors['questions'][] = $code . ' 的第 ' . ($optionIndex + 1) . ' 个选项格式错误';
                        continue;
                    }

                    $optionCode = strtoupper(trim((string) ($rawOption['code'] ?? chr(65 + $optionIndex))));
                    if (isset($optionCodes[$optionCode])) {
                        $errors['questions'][] = $code . ' 的选项 code 重复：' . $optionCode;
                    }
                    $optionCodes[$optionCode] = true;

                    $options[] = [
                        'id' => (string) ($rawOption['id'] ?? ('o' . $questionNo . '_' . ($optionIndex + 1))),
                        'db_id' => isset($rawOption['db_id']) ? (int) $rawOption['db_id'] : null,
                        'code' => $optionCode,
                        'label' => HtmlSanitizer::clean(isset($rawOption['label']) ? (string) $rawOption['label'] : ''),
                        'sort_order' => (int) ($rawOption['sort_order'] ?? $optionIndex),
                        'is_exclusive' => (bool) ($rawOption['is_exclusive'] ?? false),
                        'is_other' => (bool) ($rawOption['is_other'] ?? false),
                        'score' => isset($rawOption['score']) ? (float) $rawOption['score'] : null,
                    ];
                }

                $questions[] = [
                    'id' => (string) ($rawQuestion['id'] ?? ('q' . $questionNo)),
                    'db_id' => isset($rawQuestion['db_id']) ? (int) $rawQuestion['db_id'] : null,
                    'code' => $code,
                    'type' => $questionType,
                    'title' => HtmlSanitizer::clean(isset($rawQuestion['title']) ? (string) $rawQuestion['title'] : ''),
                    'description' => isset($rawQuestion['description'])
                        ? HtmlSanitizer::clean((string) $rawQuestion['description'])
                        : null,
                    'required' => (bool) ($rawQuestion['required'] ?? false),
                    'sort_order' => (int) ($rawQuestion['sort_order'] ?? $questionIndex),
                    'settings' => self::normalizeQuestionSettings(
                        is_array($rawQuestion['settings'] ?? null) ? $rawQuestion['settings'] : [],
                        $questionType,
                        $code,
                        $errors
                    ),
                    'options' => $options,
                ];
            }

            $groups[] = [
                'id' => (string) ($rawGroup['id'] ?? ('g' . ($groupIndex + 1))),
                'db_id' => isset($rawGroup['db_id']) ? (int) $rawGroup['db_id'] : null,
                'title' => isset($rawGroup['title']) ? (string) $rawGroup['title'] : null,
                'description' => isset($rawGroup['description']) ? (string) $rawGroup['description'] : null,
                'sort_order' => (int) ($rawGroup['sort_order'] ?? $groupIndex),
                'questions' => $questions,
            ];
        }

        $logic = $draft['logic'] ?? [];
        if (!is_array($logic)) {
            $errors['logic'][] = 'logic 必须是数组';
            $logic = [];
        }

        $settings = $draft['settings'] ?? [];
        if (!is_array($settings)) {
            $errors['settings'][] = 'settings 必须是数组';
            $settings = [];
        } elseif (isset($settings['success_text'])) {
            $settings['success_text'] = HtmlSanitizer::clean((string) $settings['success_text']);
        }

        if ($errors !== []) {
            throw ApiException::validation('草稿结构校验失败', $errors);
        }

        return [
            'title' => $title,
            'description' => $description,
            'type' => $type,
            'groups' => $groups,
            'logic' => $logic,
            'settings' => $settings,
        ];
    }

    private static function normalizeQuestionSettings(
        array $settings,
        string $questionType,
        string $code,
        array &$errors
    ): array {
        $rawRules = $settings['validation_rules'] ?? [];
        if (!is_array($rawRules)) {
            $errors['questions'][] = $code . ' 的 validation_rules 必须是数组';
            $rawRules = [];
        }

        $rules = self::normalizeValidationRules($rawRules, $code, $errors);
        if ($rules === []) {
            $rules = self::rulesFromLegacySettings($settings, $code, $errors);
        }
        $settings['validation_rules'] = $rules;
        $settings['sensitive'] = (bool) ($settings['sensitive'] ?? false)
            || CryptoService::isSensitive($questionType);

        return $settings;
    }

    private static function rulesFromLegacySettings(array $settings, string $code, array &$errors): array
    {
        $rules = [];
        $legacy = [
            'min' => 'min',
            'max' => 'max',
            'maxlength' => 'max_length',
            'min_date' => 'date_after',
            'max_date' => 'date_before',
        ];
        foreach ($legacy as $key => $type) {
            if (!isset($settings[$key]) || $settings[$key] === '') {
                continue;
            }
            $rules = array_merge($rules, self::normalizeValidationRules([
                ['type' => $type, 'value' => $settings[$key]],
            ], $code . '.' . $key, $errors));
        }

        return $rules;
    }

    private static function normalizeValidationRules(array $rawRules, string $prefix, array &$errors): array
    {
        $rules = [];
        foreach ($rawRules as $index => $rawRule) {
            $label = $prefix . '.validation_rules.' . ($index + 1);
            if (!is_array($rawRule)) {
                $errors['questions'][] = $label . ' 格式错误';
                continue;
            }

            $type = strtolower(trim((string) ($rawRule['type'] ?? '')));
            if (!isset(self::VALIDATION_RULE_TYPES[$type])) {
                $errors['questions'][] = $label . ' 的规则类型不合法';
                continue;
            }

            $value = $rawRule['value'] ?? null;
            if (is_array($value) || is_object($value)) {
                $errors['questions'][] = $label . ' 的规则值不合法';
                continue;
            }

            $message = trim(strip_tags((string) ($rawRule['message'] ?? '')));
            if ($message === '') {
                $message = self::VALIDATION_RULE_TYPES[$type];
            }

            if (in_array($type, ['min', 'max'], true)) {
                if ($value === null || $value === '' || !is_numeric($value)) {
                    $errors['questions'][] = $label . ' 需要数字规则值';
                    continue;
                }
                $value = (float) $value;
            } elseif (in_array($type, ['min_length', 'max_length'], true)) {
                if ($value === null || $value === '' || !is_numeric($value) || (int) $value < 0) {
                    $errors['questions'][] = $label . ' 需要非负整数规则值';
                    continue;
                }
                $value = (int) $value;
            } elseif (in_array($type, ['date_after', 'date_before'], true)) {
                if (!is_string($value) || trim($value) === '' || strtotime($value) === false) {
                    $errors['questions'][] = $label . ' 需要合法日期';
                    continue;
                }
                $value = trim($value);
            } elseif ($type === 'pattern') {
                if (!is_string($value) || trim($value) === '') {
                    $errors['questions'][] = $label . ' 需要正则表达式';
                    continue;
                }
                $value = trim($value);
                $delimiter = '~';
                $pattern = $delimiter . str_replace($delimiter, '\\' . $delimiter, $value) . $delimiter . 'u';
                if (@preg_match($pattern, '') === false) {
                    $errors['questions'][] = $label . ' 的正则表达式不合法';
                    continue;
                }
            } elseif ($type === 'required') {
                $value = null;
            }

            $rules[] = [
                'type' => $type,
                'value' => $value,
                'message' => substr($message, 0, 200),
            ];
        }

        return $rules;
    }
}
