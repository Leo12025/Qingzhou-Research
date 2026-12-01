<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;

final class AnswerValidator
{
    public const MAX_OTHER_TEXT_LENGTH = 200;

    public static function validate(
        array $snapshot,
        array $answers,
        bool $partial = false,
        array $hiddenCodes = [],
        array $context = []
    ): array {
        $result = self::check($snapshot, $answers, $partial, $hiddenCodes, $context);
        if ($result['errors'] !== []) {
            throw ApiException::validation('答案校验失败', $result['errors']);
        }

        return $result['validated'];
    }

    public static function check(
        array $snapshot,
        array $answers,
        bool $partial = false,
        array $hiddenCodes = [],
        array $context = []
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

            $prepared = self::prepareRichAnswer($question, $answerJson, $answerText, $context);
            $answerJson = $prepared['answer_json'];
            $answerText = $prepared['answer_text'];
            if ($prepared['error'] !== null) {
                $errors[$code][] = $prepared['error'];
                continue;
            }

            $preparedOther = self::prepareOtherAnswer($question, $answerJson, $answerText, $partial);
            $answerJson = $preparedOther['answer_json'];
            $answerText = $preparedOther['answer_text'];
            if ($preparedOther['error'] !== null) {
                $errors[$code][] = $preparedOther['error'];
                continue;
            }

            $typeError = self::checkType($question, $answerJson, $answerText);
            if ($typeError !== null) {
                $errors[$code][] = $typeError;
                continue;
            }

            $value = self::valueOf($question['type'], $answerJson, $answerText);
            if (!$partial && !empty($question['required']) && self::isEmpty($value)) {
                $errors[$code][] = self::ruleMessage($question, 'required', '本题为必答');
                continue;
            }

            foreach (self::checkRules($question, $value, $answerJson, $answerText) as $ruleError) {
                $errors[$code][] = $ruleError;
            }
            if (isset($errors[$code])) {
                continue;
            }

            $validated[] = [
                'question_code' => $code,
                'question_id' => (int) ($question['db_id'] ?? 0),
                'question_type' => $question['type'],
                'answer_json' => $answerJson,
                'answer_text' => $answerText ?? self::textValue($answerJson),
                'sensitive' => self::isSensitiveQuestion($question),
            ];
        }

        if (!$partial) {
            foreach ($questions as $code => $question) {
                if (isset($hidden[$code]) || empty($question['required'])
                    || !QuestionTypeRegistry::producesAnswer($question['type'])) {
                    continue;
                }
                if (!isset($seen[$code])) {
                    $errors[$code][] = self::ruleMessage($question, 'required', '本题为必答');
                }
            }
        }

        return ['errors' => $errors, 'validated' => $validated];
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

    /**
     * @return array{answer_json: array, answer_text: ?string, error: ?string}
     */
    private static function prepareRichAnswer(
        array $question,
        array $json,
        ?string $text,
        array $context
    ): array {
        if (($question['type'] ?? '') !== 'rich_text') {
            return ['answer_json' => $json, 'answer_text' => $text, 'error' => null];
        }

        $raw = $json['text'] ?? $json['html'] ?? $text ?? '';
        $html = HtmlSanitizer::cleanAnswer(is_string($raw) ? $raw : (string) $raw);
        $ids = AttachmentService::attachmentIdsFromHtml($html);
        if (count($ids) > AttachmentService::MAX_ANSWER_FILES) {
            return [
                'answer_json' => $json,
                'answer_text' => $text,
                'error' => '每道题最多只能引用 5 个附件',
            ];
        }

        $teamId = (int) ($context['team_id'] ?? 0);
        $sessionId = (int) ($context['session_id'] ?? 0);
        if ($teamId > 0 && $sessionId > 0) {
            $allowed = AttachmentService::answerAttachmentMap($sessionId, $teamId);
            $questionId = (int) ($question['db_id'] ?? 0);
            foreach ($ids as $id) {
                if (!isset($allowed[$id]) || $allowed[$id] !== $questionId) {
                    return [
                        'answer_json' => $json,
                        'answer_text' => $text,
                        'error' => '附件 ' . $id . ' 不属于当前答题会话或题目',
                    ];
                }
            }
        }

        $plain = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($plain === '' && $ids === []) {
            $html = '';
        }
        $json['text'] = $html;
        unset($json['html']);

        return ['answer_json' => $json, 'answer_text' => $plain, 'error' => null];
    }

    /**
     * @return array{answer_json: array, answer_text: ?string, error: ?string}
     */
    private static function prepareOtherAnswer(array $question, array $json, ?string $text, bool $partial = false): array
    {
        $type = (string) ($question['type'] ?? '');
        $otherValues = in_array($type, ['single_choice', 'multiple_choice'], true)
            ? self::optionValues($question, true)
            : [];
        if ($otherValues === []) {
            unset($json['other_text']);
            return ['answer_json' => $json, 'answer_text' => $text, 'error' => null];
        }

        $selected = self::selectedOptionValues($question, $json);
        $hasOther = false;
        foreach ($selected as $value) {
            if (in_array(strtoupper(trim((string) $value)), $otherValues, true)) {
                $hasOther = true;
                break;
            }
        }
        if (!$hasOther) {
            unset($json['other_text']);
            return ['answer_json' => $json, 'answer_text' => $text, 'error' => null];
        }

        $raw = $json['other_text'] ?? '';
        if (!is_scalar($raw)) {
            return ['answer_json' => $json, 'answer_text' => $text, 'error' => '其他项填写内容格式错误'];
        }
        $decoded = html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = trim(strip_tags($decoded));
        $normalized = preg_replace('/\s+/u', ' ', $value);
        if (is_string($normalized)) {
            $value = trim($normalized);
        }
        if ($value === '') {
            if ($partial) {
                unset($json['other_text']);
                return ['answer_json' => $json, 'answer_text' => $text, 'error' => null];
            }
            return ['answer_json' => $json, 'answer_text' => $text, 'error' => '请填写其他项内容'];
        }
        if (self::textLength($value) > self::MAX_OTHER_TEXT_LENGTH) {
            return ['answer_json' => $json, 'answer_text' => $text, 'error' => '其他项内容不能超过 200 字'];
        }

        $json['other_text'] = $value;
        $suffix = '（填写：' . $value . '）';
        $answerText = (string) ($text ?? '');
        if (strpos($answerText, $suffix) === false) {
            $answerText = trim($answerText . $suffix);
        }

        return ['answer_json' => $json, 'answer_text' => $answerText, 'error' => null];
    }

    private static function optionValues(array $question, bool $otherOnly = false): array
    {
        $values = [];
        foreach ($question['options'] ?? [] as $option) {
            if (!is_array($option) || ($otherOnly && empty($option['is_other']))) {
                continue;
            }
            $code = strtoupper(trim((string) ($option['code'] ?? '')));
            if ($code !== '') {
                $values[$code] = true;
            }
            $id = trim((string) ($option['db_id'] ?? ''));
            if ($id !== '' && $id !== '0') {
                $values[$id] = true;
            }
        }

        return array_keys($values);
    }

    private static function allowedOptionValues(array $question): array
    {
        return self::optionValues($question);
    }

    private static function selectedOptionValues(array $question, array $json): array
    {
        $type = (string) ($question['type'] ?? '');
        if (in_array($type, ['single_choice', 'dropdown', 'image_choice'], true)) {
            $value = $json['option_code'] ?? $json['option_id'] ?? '';
            return $value === '' ? [] : [(string) $value];
        }
        if (in_array($type, ['multiple_choice', 'list', 'ranking', 'percentage'], true)) {
            $values = $json['option_ids'] ?? $json['option_codes'] ?? [];
            return is_array($values) ? array_values($values) : [];
        }

        return [];
    }

    private static function isSensitiveQuestion(array $question): bool
    {
        return !empty($question['settings']['sensitive'])
            || CryptoService::isSensitive((string) ($question['type'] ?? ''));
    }

    private static function ruleMessage(array $question, string $type, string $fallback): string
    {
        $rules = $question['settings']['validation_rules'] ?? [];
        if (!is_array($rules)) {
            return $fallback;
        }
        foreach ($rules as $rule) {
            if (!is_array($rule) || ($rule['type'] ?? '') !== $type) {
                continue;
            }
            $message = trim((string) ($rule['message'] ?? ''));
            return $message === '' ? $fallback : $message;
        }

        return $fallback;
    }

    private static function checkRules(
        array $question,
        mixed $value,
        array $json,
        ?string $text
    ): array {
        $rules = $question['settings']['validation_rules'] ?? [];
        if (!is_array($rules) || self::isEmpty($value)) {
            return [];
        }

        $errors = [];
        $plain = strip_tags((string) ($text ?? self::textValue($json) ?? ''));
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $type = (string) ($rule['type'] ?? '');
            if ($type === 'required') {
                continue;
            }
            $ruleValue = $rule['value'] ?? null;
            $message = trim((string) ($rule['message'] ?? ''));
            $failed = false;

            if ($type === 'min' && is_numeric($value)) {
                $failed = (float) $value < (float) $ruleValue;
            } elseif ($type === 'max' && is_numeric($value)) {
                $failed = (float) $value > (float) $ruleValue;
            } elseif ($type === 'min_length') {
                $failed = self::textLength($plain) < (int) $ruleValue;
            } elseif ($type === 'max_length') {
                $failed = self::textLength($plain) > (int) $ruleValue;
            } elseif ($type === 'pattern') {
                $failed = self::patternMatches((string) $ruleValue, $plain) === false;
            } elseif (in_array($type, ['date_after', 'date_before'], true)) {
                $timestamp = self::answerTimestamp($question['type'] ?? '', $json, $plain);
                $limit = is_string($ruleValue) ? strtotime($ruleValue) : false;
                if ($timestamp !== null && $limit !== false) {
                    $failed = $type === 'date_after' ? $timestamp < $limit : $timestamp > $limit;
                }
            }

            if ($failed && !in_array($message, $errors, true)) {
                $errors[] = $message === '' ? '答案不符合校验规则' : $message;
            }
        }

        return $errors;
    }

    private static function textLength(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    private static function patternMatches(string $pattern, string $value): bool
    {
        $delimiter = '~';
        $normalized = $delimiter . str_replace($delimiter, '\\' . $delimiter, $pattern) . $delimiter . 'u';
        $result = @preg_match($normalized, $value);

        return $result !== false && $result === 1;
    }

    private static function answerTimestamp(string $type, array $json, string $plain): ?int
    {
        $value = '';
        if (($type === 'date' || $type === 'datetime') && isset($json[$type])) {
            $value = (string) $json[$type];
        } elseif ($type === 'date' || $type === 'datetime') {
            $value = $plain;
        }
        if ($value === '') {
            return null;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }

    private static function checkType(array $question, array $json, ?string $text): ?string
    {
        $type = (string) ($question['type'] ?? 'text');
        $allowed = self::allowedOptionValues($question);

        switch ($type) {
            case 'single_choice':
            case 'dropdown':
            case 'image_choice':
                $selected = strtoupper(trim((string) ($json['option_code'] ?? '')));
                if ($selected === '' && isset($json['option_id'])) {
                    $selected = strtoupper(trim((string) $json['option_id']));
                }
                return in_array($selected, $allowed, true) ? null : '请选择有效选项';

            case 'multiple_choice':
                $selected = $json['option_ids'] ?? $json['option_codes'] ?? [];
                if (!is_array($selected)) {
                    return '答案必须是数组';
                }
                foreach ($selected as $value) {
                    if (!in_array(strtoupper(trim((string) $value)), $allowed, true)) {
                        return '包含无效选项';
                    }
                }
                return null;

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
                return isset($json['value']) && is_numeric($json['value']) ? null : '请输入有效数字';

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
