<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class QueryService
{
    public static function import(int $surveyId, int $userId, int $teamId, int $attachmentId): array
    {
        SurveyStatsService::requireSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }

        $row = Db::table('attachments')
            ->where('id', $attachmentId)
            ->where('owner_type', 'team')
            ->where('owner_id', $teamId)
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }
        $attachment = is_array($row) ? $row : $row->toArray();
        $path = public_path() . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $attachment['path']);
        if (!is_file($path)) {
            throw ApiException::validation('数据源文件不存在');
        }

        $extension = strtolower((string) pathinfo((string) $attachment['path'], PATHINFO_EXTENSION));
        $parsed = SpreadsheetParserService::parse($path, $extension);
        $draft = self::loadDraft($surveyId);
        $settings = is_array($draft['settings'] ?? null) ? $draft['settings'] : [];
        $config = is_array($settings['query'] ?? null) ? $settings['query'] : [];
        $images = $parsed['images'];

        try {
            foreach ($parsed['rows'] as &$dataRow) {
                $rowNo = (int) $dataRow['no'];
                $data = is_array($dataRow['data']) ? $dataRow['data'] : [];
                foreach ($data as $column => $value) {
                    $key = $rowNo . ':' . $column;
                    if (!isset($images[$key])) {
                        continue;
                    }
                    $image = $images[$key];
                    $stored = AttachmentService::storeLocalFile(
                        (string) $image['tmp_path'],
                        $teamId,
                        (string) $image['original_name'],
                        (string) $image['mime']
                    );
                    $data[$column] = '@image:' . $stored['id'];
                }
                $dataRow['data'] = $data;
            }
            unset($dataRow);
        } finally {
            foreach ($images as $image) {
                $tmpPath = (string) ($image['tmp_path'] ?? '');
                if ($tmpPath !== '' && is_file($tmpPath)) {
                    @unlink($tmpPath);
                }
            }
        }

        Db::table('query_records')->where('survey_id', $surveyId)->delete();
        $now = date('Y-m-d H:i:s');
        foreach ($parsed['rows'] as $dataRow) {
            $data = is_array($dataRow['data']) ? $dataRow['data'] : [];
            Db::table('query_records')->insert([
                'team_id' => $teamId,
                'survey_id' => $surveyId,
                'channel_code' => null,
                'row_no' => (int) $dataRow['no'],
                'data_json' => self::encode($data),
                'search_text' => self::flatten($data),
                'created_at' => $now,
            ]);
        }

        $settings['query'] = array_merge($config, [
            'attachment_id' => $attachmentId,
            'columns' => $parsed['columns'],
            'row_count' => count($parsed['rows']),
            'imported_at' => $now,
        ]);
        $draft['settings'] = $settings;
        self::saveDraft($surveyId, $draft);

        return [
            'count' => count($parsed['rows']),
            'columns' => $parsed['columns'],
            'preview' => array_slice($parsed['rows'], 0, 5),
        ];
    }

    public static function config(int $surveyId, int $userId, int $teamId): array
    {
        SurveyStatsService::requireSurvey($surveyId, $userId, $teamId);

        return self::normalizeConfig(self::readConfig($surveyId));
    }

    public static function saveConfig(int $surveyId, int $userId, int $teamId, array $payload): array
    {
        SurveyStatsService::requireSurvey($surveyId, $userId, $teamId);
        if (!AccessService::canEditSurvey($userId, $surveyId)) {
            throw ApiException::authForbidden();
        }

        $draft = self::loadDraft($surveyId);
        $settings = is_array($draft['settings'] ?? null) ? $draft['settings'] : [];
        $current = is_array($settings['query'] ?? null) ? $settings['query'] : [];
        $allowedArrays = [
            'keyword_columns', 'hidden_conditions', 'hidden_columns',
            'default_conditions', 'channel_rules', 'display_columns', 'image_columns',
        ];
        foreach ($allowedArrays as $key) {
            if (array_key_exists($key, $payload)) {
                if (!is_array($payload[$key])) {
                    throw ApiException::validation('查询配置格式错误', [$key => ['必须是数组']]);
                }
                $current[$key] = $payload[$key];
            }
        }
        if (array_key_exists('title_template', $payload)) {
            if (!is_scalar($payload['title_template']) && $payload['title_template'] !== null) {
                throw ApiException::validation('查询配置格式错误', ['title_template' => ['必须是字符串']]);
            }
            $current['title_template'] = (string) $payload['title_template'];
        }
        $settings['query'] = $current;
        $draft['settings'] = $settings;
        self::saveDraft($surveyId, $draft);

        return self::normalizeConfig($current);
    }

    public static function publicQuery(string $hash, array $payload): array
    {
        $survey = SurveyService::findByShareHash($hash);
        if ($survey === null || (string) $survey['status'] !== 'collecting') {
            throw ApiException::shareHashNotFound();
        }
        if ((string) ($survey['type'] ?? '') !== 'query') {
            throw ApiException::shareHashNotFound();
        }

        $surveyId = (int) $survey['id'];
        $config = self::normalizeConfig(self::readConfig($surveyId));
        $channel = trim((string) ($payload['ch'] ?? ($payload['channel'] ?? '')));
        if (ctype_digit($channel)) {
            $channelRow = Db::table('channels')->where('id', (int) $channel)->field('code')->find();
            if ($channelRow !== null) {
                $channel = (string) $channelRow['code'];
            }
        }
        $rule = [];
        if ($channel !== '' && isset($config['channel_rules'][$channel]) && is_array($config['channel_rules'][$channel])) {
            $rule = $config['channel_rules'][$channel];
        }

        $defaultConditions = array_merge($config['default_conditions'], self::arrayList($rule['default_conditions'] ?? []));
        $hiddenConditions = array_merge($config['hidden_conditions'], self::arrayList($rule['hidden_conditions'] ?? []));
        $hiddenColumns = array_merge($config['hidden_columns'], self::arrayList($rule['hidden_columns'] ?? []));
        $displayColumns = isset($rule['display_columns']) && is_array($rule['display_columns']) && $rule['display_columns'] !== []
            ? $rule['display_columns']
            : $config['display_columns'];
        if ($displayColumns === []) {
            foreach ($config['columns'] as $column) {
                if (!in_array($column, $hiddenColumns, true)) {
                    $displayColumns[] = ['key' => $column, 'label' => $column, 'type' => 'text'];
                }
            }
        }

        $keyword = trim((string) ($payload['keyword'] ?? ''));
        $keywordColumns = $config['keyword_columns'] !== [] ? $config['keyword_columns'] : $config['columns'];
        $rows = Db::table('query_records')
            ->where('survey_id', $surveyId)
            ->order('row_no', 'asc')
            ->select()
            ->toArray();

        $matched = [];
        foreach ($rows as $row) {
            $data = json_decode((string) $row['data_json'], true);
            if (!is_array($data)) {
                continue;
            }
            if (!self::passesConditions($data, $defaultConditions, true)) {
                continue;
            }
            if (!self::passesConditions($data, $hiddenConditions, false)) {
                continue;
            }
            if ($keyword !== '' && !self::matchesKeyword($data, $keywordColumns, $keyword)) {
                continue;
            }
            $matched[] = $data;
        }

        $items = [];
        foreach (array_slice($matched, 0, 50) as $data) {
            $item = [];
            foreach ($displayColumns as $column) {
                $key = is_array($column) ? (string) ($column['key'] ?? '') : (string) $column;
                if ($key === '' || in_array($key, $hiddenColumns, true)) {
                    continue;
                }
                $label = is_array($column) ? (string) ($column['label'] ?? $key) : $key;
                $type = is_array($column) ? (string) ($column['type'] ?? 'text') : 'text';
                $value = $data[$key] ?? '';
                if ($type === 'image' && str_starts_with((string) $value, '@image:')) {
                    $attachmentId = (int) substr((string) $value, 7);
                    try {
                        $signed = AttachmentService::signedUrlForAttachment($attachmentId);
                        $value = ['url' => $signed['url'], 'expires_at' => $signed['expires_at']];
                    } catch (ApiException $exception) {
                        $value = '';
                    }
                }
                $item[] = ['key' => $key, 'label' => $label, 'type' => $type, 'value' => $value];
            }
            $items[] = [
                'title' => self::renderTitle((string) ($config['title_template'] ?? ''), $data),
                'cells' => $item,
            ];
        }

        return [
            'keyword' => $keyword,
            'total' => count($matched),
            'columns' => $displayColumns,
            'items' => $items,
            'has_more' => count($matched) > 50,
        ];
    }

    private static function normalizeConfig(array $config): array
    {
        return [
            'attachment_id' => (int) ($config['attachment_id'] ?? 0),
            'columns' => self::stringList($config['columns'] ?? []),
            'keyword_columns' => self::stringList($config['keyword_columns'] ?? []),
            'hidden_conditions' => self::arrayList($config['hidden_conditions'] ?? []),
            'hidden_columns' => self::stringList($config['hidden_columns'] ?? []),
            'default_conditions' => self::arrayList($config['default_conditions'] ?? []),
            'channel_rules' => is_array($config['channel_rules'] ?? null) ? $config['channel_rules'] : [],
            'display_columns' => self::arrayList($config['display_columns'] ?? []),
            'image_columns' => self::stringList($config['image_columns'] ?? []),
            'title_template' => (string) ($config['title_template'] ?? ''),
            'row_count' => (int) ($config['row_count'] ?? 0),
            'imported_at' => (string) ($config['imported_at'] ?? ''),
        ];
    }

    private static function readConfig(int $surveyId): array
    {
        $row = Db::table('surveys')->where('id', $surveyId)->field('draft_json')->find();
        if ($row === null) {
            return [];
        }
        $draft = json_decode((string) ($row['draft_json'] ?? ''), true);
        if (!is_array($draft)) {
            return [];
        }
        $settings = is_array($draft['settings'] ?? null) ? $draft['settings'] : [];

        return is_array($settings['query'] ?? null) ? $settings['query'] : [];
    }

    private static function loadDraft(int $surveyId): array
    {
        $row = Db::table('surveys')->where('id', $surveyId)->field('draft_json')->find();
        if ($row === null) {
            throw ApiException::shareHashNotFound();
        }
        $draft = json_decode((string) ($row['draft_json'] ?? ''), true);

        return is_array($draft) ? $draft : ['groups' => [], 'settings' => []];
    }

    private static function saveDraft(int $surveyId, array $draft): void
    {
        Db::table('surveys')->where('id', $surveyId)->update([
            'draft_json' => self::encode($draft),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function passesConditions(array $data, array $conditions, bool $expected): bool
    {
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $column = trim((string) ($condition['column'] ?? ''));
            if ($column === '') {
                continue;
            }
            $value = trim((string) ($condition['value'] ?? ''));
            $actual = trim((string) ($data[$column] ?? ''));
            if (($actual === $value) !== $expected) {
                return false;
            }
        }

        return true;
    }

    private static function matchesKeyword(array $data, array $columns, string $keyword): bool
    {
        foreach ($columns as $column) {
            $text = (string) ($data[(string) $column] ?? '');
            if ($text === '') {
                continue;
            }
            $found = function_exists('mb_stripos')
                ? mb_stripos($text, $keyword) !== false
                : stripos($text, $keyword) !== false;
            if ($found) {
                return true;
            }
        }

        return false;
    }

    private static function renderTitle(string $template, array $data): string
    {
        if ($template === '') {
            return '';
        }
        foreach ($data as $key => $value) {
            if (is_scalar($value)) {
                $template = str_replace('{' . $key . '}', (string) $value, $template);
            }
        }

        return $template;
    }

    private static function flatten(array $data): string
    {
        $values = [];
        foreach ($data as $value) {
            if (is_scalar($value)) {
                $values[] = (string) $value;
            }
        }

        return implode(' ', $values);
    }

    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $result[] = (string) $item;
            }
        }

        return array_values(array_unique($result));
    }

    private static function arrayList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $item): bool => is_array($item)));
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
