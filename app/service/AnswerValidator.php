<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;

final class AnswerValidator
{
    public static function validate(
        array $snapshot,
        array $answers,
        bool $partial = false,
        array $hiddenCodes = []
    ): array {
        $questions = self::questionMap($snapshot);
        $hidden = [];
        foreach ($hiddenCodes as $code) {
            $hidden[strtoupper(trim((string) $code))] = true;
        }
        $seen = [];
        $errors = [];
        $validated = [];

        foreach ($answers as $index => $answer) {
            if (!is_array($answer)) {
                $errors['answers'][] = '第 ' . ($index + 1) . ' 项答案格式错误';
                continue;
            }

            $code = strtoupper(trim((string) ($answer['question_code'] ?? '')));
            if ($code === '') {
                $errors['answers'][] = '第 ' . ($index + 1) . ' 项缺少 question_code';
                continue;
            }
            if (isset($hidden[$code])) {
                continue;
            }
            if (isset($seen[$code])) {
                $errors[$code][] = '同一题目重复作答';
                continue;
            }
            $seen[$code] = true;

            if (!isset($questions[$code])) {
                $errors[$code][] = '题目不存在';
                continue;
            }

            $question = $questions[$code];
            if (!QuestionTypeRegistry::producesAnswer($question['type'])) {
                continue;
            }

            $answerJson = $answer['answer_json'] ?? [];
            if (!is_array($answerJson)) {
                $errors[$code][] = 'answer_json 必须是对象';
                continue;
            }
            $answerText = isset($answer['answer_text']) ? (string) $answer['answer_text'] : null;

            $typeError = self::checkType($question, $answerJson, $answerText);
            if ($typeError !== null) {
                $errors[$code][] = $typeError;
                continue;
            }

            $value = self::valueOf($question['type'], $answerJson, $answerText);
            if (!$partial && !empty($question['required']) && self::isEmpty($value)) {
                $errors[$code][] = '本题为必答';
                continue;
            }

            $validated[] = [
                'question_code' => $code,
                'question_id' => (int) ($question['db_id'] ?? 0),
                'question_type' => $question['type'],
                'answer_json' => $answerJson,
                'answer_text' => $answerText ?? self::textValue($answerJson),
            ];
        }

        if (!$partial) {
            foreach ($questions as $code => $question) {
                if (isset($hidden[$code]) || empty($question['required'])
                    || !QuestionTypeRegistry::producesAnswer($question['type'])) {
                    continue;
                }
                if (!isset($seen[$code])) {
                    $errors[$code][] = '本题为必答';
                }
            }
        }

        if ($errors !== []) {
            throw ApiException::validation('答案校验失败', $errors);
        }

        return $validated;
    }

    public static function questionMap(array $snapshot): array
    {
        $map = [];
        foreach ($snapshot['groups'] ?? [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group['questions'] ?? [] as $question) {
                if (!is_array($question)) {
                    continue;
                }
                $code = strtoupper(trim((string) ($question['code'] ?? '')));
                if ($code !== '') {
                    $map[$code] = $question;
                }
            }
        }

        return $map;
    }

    private static function checkType(array $question, array $json, ?string $text): ?string
    {
        $type = (string) ($question['type'] ?? 'text');
        $options = $question['options'] ?? [];
        $optionCodes = array_map(static fn($option) => strtoupper((string) ($option['code'] ?? '')), $options);

        switch ($type) {
            case 'single_choice':
            case 'dropdown':
            case 'image_choice':
                $selected = strtoupper((string) ($json['option_code'] ?? ''));
                if ($selected === '' && isset($json['option_id'])) {
                    $selected = (string) $json['option_id'];
                }
                return in_array($selected, $optionCodes, true) || in_array($selected, array_map('strval', array_column($options, 'db_id')), true)
                    ? null
                    : '请选择有效选项';

            case 'multiple_choice':
            case 'list':
            case 'ranking':
            case 'percentage':
                $selected = $json['option_ids'] ?? $json['option_codes'] ?? [];
                if (!is_array($selected)) {
                    return '答案必须是数组';
                }
                if ($type === 'percentage') {
                    $sum = 0;
                    foreach ($json['items'] ?? [] as $item) {
                        if (is_array($item)) {
                            $sum += (float) ($item['value'] ?? 0);
                        }
                    }
                    if (abs($sum - 100) > 0.01) {
                        return '比重合计必须等于 100';
                    }
                }
                return null;

            case 'matrix_single':
            case 'matrix_multiple':
            case 'matrix_rating':
                return is_array($json['rows'] ?? null) ? null : '矩阵答案格式错误';

            case 'phone':
                $value = (string) ($json['text'] ?? $text ?? '');
                return preg_match('/^1[3-9]\d{9}$/', $value) ? null : '手机号格式错误';

            case 'email':
                $value = (string) ($json['text'] ?? $text ?? '');
                return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? null : '邮箱格式错误';

            case 'id_card':
                $value = (string) ($json['text'] ?? $text ?? '');
                return preg_match('/^\d{17}[\dXx]$/', $value) ? null : '身份证号格式错误';

            case 'number':
            case 'rating':
            case 'slider':
            case 'calculation':
                if (!isset($json['value']) || !is_numeric($json['value'])) {
                    return '请输入有效数字';
                }
                $value = (float) $json['value'];
                $settings = $question['settings'] ?? [];
                if (isset($settings['min']) && $value < (float) $settings['min']) {
                    return '数值小于最小值';
                }
                if (isset($settings['max']) && $value > (float) $settings['max']) {
                    return '数值大于最大值';
                }
                return null;

            case 'date':
                $value = (string) ($json['date'] ?? $text ?? '');
                return strtotime($value) !== false ? null : '日期格式错误';

            case 'datetime':
                $value = (string) ($json['datetime'] ?? $text ?? '');
                return strtotime($value) !== false ? null : '日期时间格式错误';

            case 'time':
                $value = (string) ($json['time'] ?? $text ?? '');
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? null : '时间格式错误';

            case 'true_false':
                return array_key_exists('value', $json) ? null : '请作答';

            case 'address':
                return isset($json['province'], $json['city'], $json['district']) ? null : '请填写完整省市区';

            case 'multi_text':
                return is_array($json['items'] ?? null) ? null : '多项填空格式错误';

            case 'file_upload':
            case 'signature':
            case 'exam_file':
                return is_array($json['attachment_ids'] ?? $json['files'] ?? null) ? null : '附件格式错误';

            case 'rich_text':
            case 'url':
            case 'text':
            case 'textarea':
            case 'blank_fill':
            case 'essay':
                return is_string($json['text'] ?? $json['plain'] ?? $text ?? null) ? null : '请输入文本';

            default:
                return null;
        }
    }

    private static function valueOf(string $type, array $json, ?string $text): mixed
    {
        if (in_array($type, ['single_choice', 'dropdown', 'image_choice'], true)) {
            return $json['option_code'] ?? $json['option_id'] ?? null;
        }
        if (in_array($type, ['matrix_single', 'matrix_multiple', 'matrix_rating'], true)) {
            return $json['rows'] ?? null;
        }
        if (in_array($type, ['file_upload', 'signature', 'exam_file'], true)) {
            return $json['attachment_ids'] ?? $json['files'] ?? null;
        }
        if ($type === 'number' || $type === 'rating' || $type === 'slider' || $type === 'calculation') {
            return $json['value'] ?? null;
        }
        if ($type === 'true_false') {
            return $json['value'] ?? null;
        }
        if (in_array($type, ['multiple_choice', 'list', 'ranking', 'percentage'], true)) {
            return $json['option_ids'] ?? $json['option_codes'] ?? [];
        }
        if ($type === 'address') {
            return $json['province'] ?? null;
        }

        return $json['text'] ?? $json['plain'] ?? $text;
    }

    private static function textValue(array $json): ?string
    {
        foreach (['text', 'plain', 'datetime', 'date', 'time'] as $key) {
            if (isset($json[$key]) && is_scalar($json[$key])) {
                return (string) $json[$key];
            }
        }

        return null;
    }

    private static function isEmpty(mixed $value): bool
    {
        if ($value === null || $value === false || $value === '') {
            return true;
        }

        return is_array($value) && $value === [];
    }
}
