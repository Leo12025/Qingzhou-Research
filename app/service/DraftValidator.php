<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;

final class DraftValidator
{
    private const SURVEY_TYPES = ['survey', 'form', 'exam', 'vote', 'query'];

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

    public const OBJECTIVE_EXAM_TYPES = [
        'single_choice',
        'multiple_choice',
        'true_false',
        'blank_fill',
        'calculation',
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
                        'quota' => self::normalizeOptionQuota(
                            $rawOption['quota'] ?? null,
                            $questionType,
                            $code . ' 的选项 ' . $optionCode,
                            $errors
                        ),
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
                        $errors,
                        $type === 'exam'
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
        } else {
            if (isset($settings['success_text'])) {
                $settings['success_text'] = HtmlSanitizer::clean((string) $settings['success_text']);
            }
            if (array_key_exists('theme', $settings)) {
                if (!is_array($settings['theme'])) {
                    $errors['settings'][] = 'settings.theme 必须是对象';
                    $settings['theme'] = PlatformSettingsService::SURVEY_THEME_DEFAULTS;
                } else {
                    $settings['theme'] = PlatformSettingsService::normalizeSurveyTheme($settings['theme']);
                }
            }
        }
        if ($type === 'exam') {
            $rawExam = $settings['exam'] ?? [];
            $settings['exam'] = self::normalizeExamSettings(
                is_array($rawExam) ? $rawExam : [],
                $errors
            );
            if (!is_array($rawExam)) {
                $errors['settings'][] = 'settings.exam 必须是数组';
            }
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

    private static function normalizeOptionQuota(
        mixed $value,
        string $questionType,
        string $label,
        array &$errors
    ): ?int {
        if ($value === null || $value === '' || $value === false || $value === 0 || $value === '0') {
            return null;
        }
        if (!OptionQuotaService::supports($questionType)) {
            $errors['questions'][] = $label . '：仅选择类题型支持设置名额配额';
            return null;
        }
        if (is_bool($value) || !is_scalar($value) || !is_numeric($value)
            || (float) $value != (float) (int) $value || (int) $value <= 0) {
            $errors['questions'][] = $label . ' 的名额配额必须是正整数';
            return null;
        }

        return (int) $value;
    }

    private static function normalizeQuestionSettings(
        array $settings,
        string $questionType,
        string $code,
        array &$errors,
        bool $exam = false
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
        if ($exam) {
            $rawExam = $settings['exam'] ?? [];
            $settings['exam'] = self::normalizeQuestionExamSettings(
                is_array($rawExam) ? $rawExam : [],
                $questionType,
                $code,
                $errors
            );
        }

        return $settings;
    }

    private static function normalizeExamSettings(array $exam, array &$errors): array
    {
        $duration = self::positiveIntOrNull($exam['duration_min'] ?? null, 'settings.exam.duration_min', $errors);
        $passScore = self::numberAtLeast($exam['pass_score'] ?? 0, 0, 'settings.exam.pass_score', $errors);
        $totalScore = self::numberAtLeast($exam['total_score'] ?? 100, 0, 'settings.exam.total_score', $errors);
        if ($totalScore !== null && $totalScore <= 0) {
            $errors['settings'][] = 'settings.exam.total_score 必须大于 0';
            $totalScore = null;
        }

        $sampleCount = self::positiveIntOrNull($exam['sample_count'] ?? null, 'settings.exam.sample_count', $errors);
        $shuffleQuestions = self::normalizeBool($exam['shuffle_questions'] ?? false, 'settings.exam.shuffle_questions', $errors);
        $shuffleOptions = self::normalizeBool($exam['shuffle_options'] ?? false, 'settings.exam.shuffle_options', $errors);
        $maxAttempts = self::intAtLeast($exam['max_attempts'] ?? 1, 1, 'settings.exam.max_attempts', $errors);

        $release = strtolower(trim((string) ($exam['result_release'] ?? 'immediate')));
        if (!in_array($release, ['immediate', 'manual', 'scheduled'], true)) {
            $errors['settings'][] = 'settings.exam.result_release 只能是 immediate/manual/scheduled';
            $release = 'immediate';
        }
        $releaseAt = self::datetimeOrNull($exam['release_at'] ?? null, 'settings.exam.release_at', $errors);
        if ($release === 'scheduled' && $releaseAt === null) {
            $errors['settings'][] = 'settings.exam.scheduled 时必须设置 release_at';
        }

        return [
            'duration_min' => $duration,
            'pass_score' => $passScore ?? 0.0,
            'total_score' => $totalScore ?? 100.0,
            'sample_count' => $sampleCount,
            'shuffle_questions' => $shuffleQuestions,
            'shuffle_options' => $shuffleOptions,
            'max_attempts' => $maxAttempts ?? 1,
            'result_release' => $release,
            'release_at' => $releaseAt,
        ];
    }

    private static function normalizeQuestionExamSettings(
        array $exam,
        string $questionType,
        string $code,
        array &$errors
    ): array {
        $score = self::numberAtLeast($exam['score'] ?? 1, 0, $code . '.settings.exam.score', $errors);

        $rawAnswer = $exam['answer'] ?? '';
        $answer = '';
        if (is_array($rawAnswer) || is_object($rawAnswer)) {
            $errors['questions'][] = $code . ' 的 settings.exam.answer 必须是字符串';
        } elseif (is_scalar($rawAnswer)) {
            $answer = trim((string) $rawAnswer);
        } else {
            $errors['questions'][] = $code . ' 的 settings.exam.answer 必须是字符串';
        }

        $points = [];
        $rawPoints = $exam['knowledge_points'] ?? [];
        if (!is_array($rawPoints)) {
            $errors['questions'][] = $code . ' 的 settings.exam.knowledge_points 必须是数组';
        } else {
            foreach ($rawPoints as $point) {
                if (is_scalar($point)) {
                    $point = trim((string) $point);
                    if ($point !== '') {
                        $points[] = $point;
                    }
                }
            }
        }

        $manualDefault = !in_array($questionType, self::OBJECTIVE_EXAM_TYPES, true);
        $manual = array_key_exists('manual_grading', $exam)
            ? self::normalizeBool(
                $exam['manual_grading'],
                $code . '.settings.exam.manual_grading',
                $errors,
                $manualDefault
            )
            : $manualDefault;
        if ($manualDefault) {
            $manual = true;
        }

        $rawAnalysis = $exam['analysis'] ?? null;
        $analysis = null;
        if (is_scalar($rawAnalysis)) {
            $analysis = trim((string) $rawAnalysis);
            $analysis = $analysis === '' ? null : $analysis;
        }

        return [
            'score' => $score ?? 1.0,
            'answer' => $answer,
            'knowledge_points' => array_values(array_unique($points)),
            'manual_grading' => $manual,
            'analysis' => $analysis,
        ];
    }

    private static function positiveIntOrNull(mixed $value, string $label, array &$errors): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value) || !is_scalar($value) || !is_numeric($value)
            || (float) $value != (float) (int) $value || (int) $value <= 0) {
            $errors['settings'][] = $label . ' 必须是正整数或 null';
            return null;
        }

        return (int) $value;
    }

    private static function intAtLeast(mixed $value, int $min, string $label, array &$errors): ?int
    {
        if (is_bool($value) || !is_scalar($value) || !is_numeric($value)
            || (float) $value != (float) (int) $value || (int) $value < $min) {
            $errors['settings'][] = $label . ' 必须是大于等于 ' . $min . ' 的整数';
            return null;
        }

        return (int) $value;
    }

    private static function numberAtLeast(mixed $value, float $min, string $label, array &$errors): ?float
    {
        $bucket = str_starts_with($label, 'settings.') ? 'settings' : 'questions';
        if (is_bool($value) || !is_scalar($value) || trim((string) $value) === '' || !is_numeric($value)) {
            $errors[$bucket][] = $label . ' 必须是数字';
            return null;
        }
        if ((float) $value < $min) {
            $errors[$bucket][] = $label . ' 不能小于 ' . $min;
            return null;
        }

        return (float) $value;
    }

    private static function normalizeBool(mixed $value, string $label, array &$errors, bool $fallback = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }
        if (is_float($value) && in_array((float) $value, [0.0, 1.0], true)) {
            return (float) $value === 1.0;
        }

        $errors[str_starts_with($label, 'settings.') ? 'settings' : 'questions'][] = $label . ' 必须是布尔值';
        return $fallback;
    }

    private static function datetimeOrNull(mixed $value, string $label, array &$errors): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || trim($value) === '' || strtotime($value) === false) {
            $errors['settings'][] = $label . ' 必须是合法日期时间';
            return null;
        }

        return date('Y-m-d H:i:s', (int) strtotime($value));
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
