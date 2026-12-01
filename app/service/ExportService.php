<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use RuntimeException;
use Throwable;
use think\facade\Db;

final class ExportService
{
    private const FORMATS = ['csv', 'xls', 'doc'];
    private const MODES = ['masked', 'full'];
    private const MIME_BY_FORMAT = [
        'csv' => 'text/csv',
        'xls' => 'application/vnd.ms-excel',
        'doc' => 'application/msword',
    ];

    public static function create(int $surveyId, int $userId, int $teamId, array $payload, string $ip = ''): array
    {
        SurveyStatsService::requireSurvey($surveyId, $userId, $teamId);

        $format = strtolower(trim((string) ($payload['format'] ?? '')));
        if (!in_array($format, self::FORMATS, true)) {
            throw ApiException::validation('导出格式不支持', [
                'format' => ['仅支持 csv、xls 或 doc'],
            ]);
        }
        $requestedMode = strtolower(trim((string) ($payload['mode'] ?? 'masked')));
        if ($requestedMode === '') {
            $requestedMode = 'masked';
        }
        if (!in_array($requestedMode, self::MODES, true)) {
            throw ApiException::validation('导出模式不支持', [
                'mode' => ['仅支持 masked 或 full'],
            ]);
        }

        $filters = $payload['filters'] ?? [];
        if (!is_array($filters)) {
            throw ApiException::validation('筛选条件格式错误', [
                'filters' => ['必须是对象'],
            ]);
        }
        if ($filters === []) {
            $filters = $payload;
            unset($filters['format'], $filters['mode']);
        }
        $normalized = SurveyStatsService::normalizeFilters($surveyId, $filters);
        $mode = self::effectiveMode($surveyId, $userId, $requestedMode);
        $now = date('Y-m-d H:i:s');

        $jobId = (int) Db::table('export_jobs')->insertGetId([
            'team_id' => $teamId,
            'survey_id' => $surveyId,
            'user_id' => $userId,
            'format' => $format,
            'mode' => $mode,
            'filters_json' => self::encode($normalized),
            'status' => 'pending',
            'attachment_id' => null,
            'error_msg' => null,
            'created_at' => $now,
            'finished_at' => null,
        ]);

        if ($mode === 'full') {
            Db::table('operation_logs')->insert([
                'user_id' => $userId,
                'survey_id' => $surveyId,
                'action' => 'export_full',
                'target' => 'export_job:' . $jobId,
                'detail_json' => self::encode([
                    'job_id' => $jobId,
                    'format' => $format,
                    'mode' => $mode,
                    'filters' => $normalized,
                ]),
                'ip' => $ip === '' ? null : substr($ip, 0, 64),
                'created_at' => $now,
            ]);
        }

        return ['job_id' => $jobId, 'status' => 'pending'];
    }

    public static function status(int $jobId, int $userId, int $teamId): array
    {
        $row = Db::table('export_jobs')
            ->where('id', $jobId)
            ->where('team_id', $teamId)
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }
        $job = is_array($row) ? $row : $row->toArray();
        if (!AccessService::canViewSurvey($userId, (int) $job['survey_id'])) {
            throw ApiException::authForbidden();
        }

        if (in_array((string) $job['status'], ['pending', 'failed'], true)) {
            self::generate($jobId);
            $job = self::job($jobId) ?? $job;
        }

        $attachmentId = (int) ($job['attachment_id'] ?? 0);
        $downloadUrl = null;
        $expiresAt = null;
        if ((string) $job['status'] === 'done' && $attachmentId > 0) {
            $attachment = Db::table('attachments')
                ->where('id', $attachmentId)
                ->where('owner_type', 'team')
                ->where('owner_id', $teamId)
                ->find();
            if ($attachment === null) {
                self::failJob($jobId, '导出附件不存在');
                self::generate($jobId);
                $job = self::job($jobId) ?? $job;
                $attachmentId = (int) ($job['attachment_id'] ?? 0);
            }
            if ((string) $job['status'] === 'done' && $attachmentId > 0) {
                $signed = AttachmentService::signedUrlForAttachmentOnce($attachmentId);
                $downloadUrl = (string) ($signed['url'] ?? '');
                $expiresAt = (string) ($signed['expires_at'] ?? '');
            }
        }

        return [
            'job_id' => $jobId,
            'status' => (string) ($job['status'] ?? 'failed'),
            'format' => (string) ($job['format'] ?? ''),
            'mode' => (string) ($job['mode'] ?? 'masked'),
            'attachment_id' => $attachmentId > 0 ? $attachmentId : null,
            'download_url' => $downloadUrl,
            'expires_at' => $expiresAt,
            'error_msg' => (string) ($job['error_msg'] ?? ''),
        ];
    }

    /**
     * 响应结束后生成附件；processing/done 状态不会被重复处理。
     */
    public static function generate(int $jobId): void
    {
        $claimed = Db::table('export_jobs')
            ->where('id', $jobId)
            ->whereIn('status', ['pending', 'failed'])
            ->update([
                'status' => 'processing',
                'error_msg' => null,
                'finished_at' => null,
            ]);
        if ($claimed === 0) {
            return;
        }

        $job = self::job($jobId);
        if ($job === null) {
            return;
        }

        try {
            $filters = json_decode((string) ($job['filters_json'] ?? ''), true);
            if (!is_array($filters)) {
                throw new RuntimeException('导出筛选条件解析失败');
            }

            $surveyId = (int) $job['survey_id'];
            $teamId = (int) $job['team_id'];
            $userId = (int) $job['user_id'];
            $format = (string) $job['format'];
            if (!in_array($format, self::FORMATS, true)) {
                throw new RuntimeException('导出格式不支持');
            }
            $mode = self::effectiveMode($surveyId, $userId, (string) $job['mode']);

            $data = SurveyStatsService::exportData($surveyId, $userId, $teamId, $filters);
            [$headers, $rows] = self::buildTable($data, $mode);
            $content = self::render($format, $headers, $rows, $surveyId);
            $stored = self::storeAttachment($teamId, $format, $content, $surveyId);

            Db::table('export_jobs')->where('id', $jobId)->update([
                'status' => 'done',
                'mode' => $mode,
                'attachment_id' => $stored['id'],
                'error_msg' => null,
                'finished_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $exception) {
            self::failJob($jobId, $exception->getMessage());
        }
    }

    private static function job(int $jobId): ?array
    {
        $row = Db::table('export_jobs')->where('id', $jobId)->find();
        if ($row === null) {
            return null;
        }

        return is_array($row) ? $row : $row->toArray();
    }

    private static function effectiveMode(int $surveyId, int $userId, string $mode): string
    {
        if ($mode !== 'full' || !AccessService::canExportPii($userId, $surveyId)) {
            return 'masked';
        }
        $settings = Db::table('survey_settings')
            ->where('survey_id', $surveyId)
            ->field('allow_full_export')
            ->find();
        if ($settings === null || (int) ($settings['allow_full_export'] ?? 0) !== 1) {
            return 'masked';
        }

        return 'full';
    }

    private static function failJob(int $jobId, string $message): void
    {
        Db::table('export_jobs')->where('id', $jobId)->update([
            'status' => 'failed',
            'error_msg' => substr($message, 0, 500),
            'finished_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function buildTable(array $data, string $mode): array
    {
        $questionMap = $data['question_map'] ?? [];
        $codes = array_keys($questionMap);
        foreach ($data['answers_by_record'] ?? [] as $answer) {
            $code = strtoupper((string) ($answer['question_code'] ?? ''));
            if ($code !== '') {
                $codes[] = $code;
            }
        }
        $codes = array_values(array_unique(array_filter($codes)));

        $headers = ['答卷ID', '提交时间', '渠道ID', '地区', '状态', '作答时长(秒)'];
        foreach ($codes as $code) {
            $title = (string) ($questionMap[$code]['title'] ?? '');
            $headers[] = $title === '' ? $code : $title . '（' . $code . '）';
        }

        $answersByRecord = [];
        foreach ($data['answers_by_record'] ?? [] as $answer) {
            $recordId = (int) ($answer['record_id'] ?? 0);
            $code = strtoupper((string) ($answer['question_code'] ?? ''));
            if ($recordId > 0 && $code !== '') {
                $answersByRecord[$recordId][$code] = self::formatExportAnswer($answer, $mode);
            }
        }

        $rows = [];
        foreach ($data['records'] ?? [] as $record) {
            $recordId = (int) ($record['id'] ?? 0);
            $region = json_decode((string) ($record['region_json'] ?? ''), true);
            $row = [
                $recordId,
                (string) ($record['submitted_at'] ?? ''),
                isset($record['channel_id']) ? (int) $record['channel_id'] : '',
                is_array($region) ? self::flattenRegion($region) : '',
                (string) ($record['status'] ?? ''),
                (int) ($record['duration_sec'] ?? 0),
            ];
            foreach ($codes as $code) {
                $row[] = $answersByRecord[$recordId][$code] ?? '';
            }
            $rows[] = $row;
        }

        return [$headers, $rows];
    }

    private static function formatExportAnswer(array $answer, string $mode): string
    {
        $sensitive = (int) ($answer['is_sensitive'] ?? 0) === 1;
        if (!$sensitive) {
            return self::plainAnswerText($answer);
        }

        if ($mode === 'full' && (int) ($answer['key_version'] ?? 0) === 1
            && (string) ($answer['answer_cipher'] ?? '') !== '') {
            try {
                $plain = CryptoService::decrypt(
                    (string) $answer['answer_cipher'],
                    (string) setting('APP_KEY', '')
                );
                $json = json_decode($plain, true);
                if (is_array($json)) {
                    $text = self::plainTextFromJson($json);
                    if ($text !== '') {
                        return $text;
                    }
                } elseif (is_scalar($json)) {
                    return (string) $json;
                }
            } catch (Throwable $exception) {
                // 解密失败按脱敏值输出。
            }
        }

        return (string) ($answer['masked_text'] ?? '******');
    }

    private static function plainAnswerText(array $answer): string
    {
        $text = $answer['answer_text'] ?? null;
        if (is_scalar($text) && (string) $text !== '') {
            return (string) $text;
        }
        $json = json_decode((string) ($answer['answer_json'] ?? ''), true);

        return is_array($json) ? self::plainTextFromJson($json) : '';
    }

    private static function plainTextFromJson(array $json): string
    {
        $values = [];
        self::collectScalarValues($json, $values);

        return implode(' / ', array_slice($values, 0, 20));
    }

    private static function collectScalarValues(mixed $value, array &$values): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if ($key === 'masked') {
                    continue;
                }
                self::collectScalarValues($item, $values);
            }
            return;
        }
        if (!is_scalar($value)) {
            return;
        }
        $text = trim((string) $value);
        if ($text !== '') {
            $values[] = $text;
        }
    }

    private static function flattenRegion(mixed $region): string
    {
        $values = [];
        self::collectScalarValues($region, $values);

        return implode(' / ', array_slice($values, 0, 10));
    }

    private static function render(string $format, array $headers, array $rows, int $surveyId): string
    {
        if ($format === 'csv') {
            return self::renderCsv($headers, $rows);
        }
        if ($format === 'xls') {
            return self::renderXls($headers, $rows);
        }

        return self::renderDoc($headers, $rows, $surveyId);
    }

    private static function renderCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'w+');
        if ($handle === false) {
            throw ApiException::internalError();
        }
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, array_map([self::class, 'sanitizeCell'], $headers), ',', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($handle, array_map([self::class, 'sanitizeCell'], $row), ',', '"', '\\');
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        if ($content === false) {
            throw ApiException::internalError();
        }

        return $content;
    }

    private static function renderXls(array $headers, array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<?mso-application progid="Excel.Sheet"?>' . "\n"
            . '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"'
            . ' xmlns:o="urn:schemas-microsoft-com:office:office"'
            . ' xmlns:x="urn:schemas-microsoft-com:office:excel"'
            . ' xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"'
            . ' xmlns:html="http://www.w3.org/TR/REC-html40">'
            . '<Worksheet ss:Name="Responses"><Table>';
        $xml .= self::renderXlsRow($headers);
        foreach ($rows as $row) {
            $xml .= self::renderXlsRow($row);
        }

        return $xml . '</Table></Worksheet></Workbook>';
    }

    private static function renderXlsRow(array $cells): string
    {
        $xml = '<Row>';
        foreach ($cells as $cell) {
            $xml .= '<Cell><Data ss:Type="String">'
                . self::escapeXml(self::sanitizeCell($cell))
                . '</Data></Cell>';
        }

        return $xml . '</Row>';
    }

    private static function renderDoc(array $headers, array $rows, int $surveyId): string
    {
        $html = '<!doctype html><html xmlns:o="urn:schemas-microsoft-com:office:office"'
            . ' xmlns:w="urn:schemas-microsoft-com:office:word">'
            . '<head><meta charset="utf-8"><title>'
            . self::escapeHtml('问卷 ' . $surveyId . ' 答卷导出')
            . '</title></head><body><table border="1" cellspacing="0" cellpadding="4"><thead><tr>';
        foreach ($headers as $header) {
            $html .= '<th>' . self::escapeHtml(self::sanitizeCell($header)) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>' . self::escapeHtml(self::sanitizeCell($cell)) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></body></html>';
    }

    private static function sanitizeCell(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        $text = trim($text);
        if ($text !== '' && preg_match('/^[=+\-@]/', $text) === 1) {
            $text = "'" . $text;
        }

        return $text;
    }

    private static function escapeXml(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @return array{id: int, key: string}
     */
    private static function storeAttachment(int $teamId, string $format, string $content, int $surveyId): array
    {
        if ($teamId <= 0) {
            throw ApiException::authForbidden();
        }
        $key = sprintf(
            'team/%d/%s/%s.%s',
            $teamId,
            date('Ymd'),
            bin2hex(random_bytes(12)),
            $format
        );
        $path = public_path() . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $key);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw ApiException::internalError();
        }
        if (file_put_contents($path, $content) === false) {
            throw ApiException::internalError();
        }

        $id = (int) Db::table('attachments')->insertGetId([
            'owner_type' => 'team',
            'owner_id' => $teamId,
            'disk' => 'local',
            'path' => $key,
            'original_name' => 'survey_' . $surveyId . '_' . date('Ymd_His') . '.' . $format,
            'mime_type' => self::MIME_BY_FORMAT[$format],
            'size' => strlen($content),
            'sha256' => hash('sha256', $content),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return ['id' => $id, 'key' => $key];
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
