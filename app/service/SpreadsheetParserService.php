<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use DOMDocument;
use DOMXPath;
use ZipArchive;

final class SpreadsheetParserService
{
    private const MAX_XML_ENTRY_BYTES = 16 * 1024 * 1024;
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    private const MAX_TOTAL_IMAGE_BYTES = 50 * 1024 * 1024;
    private const MAX_IMAGE_COUNT = 100;

    /**
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, images: array<int, array<string, mixed>>}
     */
    public static function parse(string $path, string $extension): array
    {
        $extension = strtolower(trim($extension));
        if ($extension === 'csv') {
            return self::parseCsv($path);
        }
        if ($extension === 'xlsx') {
            return self::parseXlsx($path);
        }

        throw ApiException::validation('不支持的表格格式', [
            'file' => ['仅支持 CSV 或 XLSX'],
        ]);
    }

    /**
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, images: array<int, array<string, mixed>>}
     */
    private static function parseCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw ApiException::validation('表格文件无法读取');
        }

        $lines = [];
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if ($row === [null] || $row === []) {
                continue;
            }
            if ($lines === [] && isset($row[0])) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
            }
            $lines[] = array_map(static fn(mixed $cell): string => trim((string) $cell), $row);
        }
        fclose($handle);

        if ($lines === []) {
            throw ApiException::validation('表格内容为空');
        }

        $columns = self::uniqueColumns(array_shift($lines));
        $rows = [];
        foreach ($lines as $index => $cells) {
            $data = [];
            foreach ($columns as $columnIndex => $column) {
                $data[$column] = (string) ($cells[$columnIndex] ?? '');
            }
            $rows[] = ['no' => $index + 2, 'data' => $data, 'refs' => []];
        }

        return ['columns' => $columns, 'rows' => $rows, 'images' => []];
    }

    /**
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, images: array<int, array<string, mixed>>}
     */
    private static function parseXlsx(string $path): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw ApiException::validation('服务器未启用 ZIP 扩展，无法解析 XLSX');
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw ApiException::validation('XLSX 文件无法打开');
        }

        $sharedStrings = self::readSharedStrings($zip);
        $sheetPath = self::findSheetPath($zip);
        $sheetXml = self::readZipEntry($zip, $sheetPath, self::MAX_XML_ENTRY_BYTES);
        if (!is_string($sheetXml)) {
            $zip->close();
            throw ApiException::validation('XLSX 工作表缺失');
        }

        $cells = [];
        $refs = [];
        $sheetDoc = self::loadXml($sheetXml);
        $xpath = new DOMXPath($sheetDoc);
        $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $rowNodes = $xpath->query('//m:sheetData/m:row');
        if ($rowNodes !== false) {
            foreach ($rowNodes as $rowNode) {
                $rowNo = (int) $rowNode->getAttribute('r');
                $cellNodes = $xpath->query('m:c', $rowNode);
                if ($cellNodes === false) {
                    continue;
                }
                foreach ($cellNodes as $cellNode) {
                    $ref = (string) $cellNode->getAttribute('r');
                    $column = preg_replace('/\d+$/', '', $ref) ?? '';
                    if ($column === '') {
                        continue;
                    }
                    $cells[$rowNo][$column] = self::cellValue($xpath, $cellNode, $sharedStrings);
                    $refs[$rowNo][$column] = $ref;
                }
            }
        }

        $images = self::readImages($zip, $sheetPath);
        $zip->close();

        $header = $cells[1] ?? [];
        ksort($header);
        $columns = self::uniqueColumns(array_values($header));
        if ($columns === []) {
            foreach (array_keys($header) as $index => $letter) {
                $columns[] = '列' . ($index + 1) . '(' . $letter . ')';
            }
        }
        $columnByLetter = [];
        $letterIndex = 0;
        foreach (array_keys($header) as $letter) {
            $columnByLetter[(string) $letter] = $columns[$letterIndex] ?? ('列' . ($letterIndex + 1));
            $letterIndex++;
        }

        $rows = [];
        $rowNumbers = array_keys($cells);
        sort($rowNumbers);
        foreach ($rowNumbers as $rowNo) {
            if ($rowNo === 1) {
                continue;
            }
            $data = [];
            foreach ($columns as $column) {
                $data[$column] = '';
            }
            foreach ($cells[$rowNo] as $letter => $value) {
                $column = $columnByLetter[(string) $letter] ?? (string) $letter;
                $data[$column] = $value;
            }
            $rows[] = [
                'no' => $rowNo,
                'data' => $data,
                'refs' => $refs[$rowNo] ?? [],
            ];
        }

        $imageMap = [];
        foreach ($images as $image) {
            $column = (string) ($image['column'] ?? '');
            $rowNo = (int) ($image['row'] ?? 0);
            $letterIndex = 0;
            foreach (array_keys($header) as $letter) {
                if ((string) $letter === $column) {
                    break;
                }
                $letterIndex++;
            }
            $dataColumn = $columns[$letterIndex] ?? $column;
            $imageMap[$rowNo . ':' . $dataColumn] = $image;
        }

        return ['columns' => $columns, 'rows' => $rows, 'images' => $imageMap];
    }

    /**
     * @return array<int, string>
     */
    private static function uniqueColumns(array $columns): array
    {
        $result = [];
        $seen = [];
        foreach ($columns as $index => $column) {
            $name = trim((string) $column);
            if ($name === '') {
                $name = '列' . ($index + 1);
            }
            $base = $name;
            $suffix = 2;
            while (isset($seen[$name])) {
                $name = $base . '_' . $suffix;
                $suffix++;
            }
            $seen[$name] = true;
            $result[] = $name;
        }

        return $result;
    }

    private static function loadXml(string $xml): DOMDocument
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $doc;
    }

    /**
     * @return array<int, string>
     */
    private static function readSharedStrings(ZipArchive $zip): array
    {
        $xml = self::readZipEntry($zip, 'xl/sharedStrings.xml', self::MAX_XML_ENTRY_BYTES);
        if (!is_string($xml)) {
            return [];
        }
        $doc = self::loadXml($xml);
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $nodes = $xpath->query('//m:si');
        if ($nodes === false) {
            return [];
        }

        $strings = [];
        foreach ($nodes as $node) {
            $textNodes = $xpath->query('.//m:t', $node);
            $text = '';
            if ($textNodes !== false) {
                foreach ($textNodes as $textNode) {
                    $text .= $textNode->textContent;
                }
            }
            $strings[] = $text;
        }

        return $strings;
    }

    private static function findSheetPath(ZipArchive $zip): string
    {
        $candidate = 'xl/worksheets/sheet1.xml';
        if ($zip->locateName($candidate) !== false) {
            return $candidate;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_starts_with($name, 'xl/worksheets/') && str_ends_with($name, '.xml')) {
                return $name;
            }
        }

        return $candidate;
    }

    private static function cellValue(DOMXPath $xpath, \DOMElement $cell, array $sharedStrings): string
    {
        $type = (string) $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            $textNodes = $xpath->query('.//m:t', $cell);
            $text = '';
            if ($textNodes !== false) {
                foreach ($textNodes as $node) {
                    $text .= $node->textContent;
                }
            }

            return $text;
        }

        $valueNode = $xpath->query('m:v', $cell)->item(0);
        $value = $valueNode === null ? '' : (string) $valueNode->textContent;
        if ($type === 's') {
            return (string) ($sharedStrings[(int) $value] ?? '');
        }

        return $value;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function readImages(ZipArchive $zip, string $sheetPath): array
    {
        $sheetName = basename($sheetPath);
        $relsPath = dirname($sheetPath) . '/_rels/' . $sheetName . '.rels';
        $relsXml = self::readZipEntry($zip, $relsPath, self::MAX_XML_ENTRY_BYTES);
        if (!is_string($relsXml)) {
            return [];
        }
        $relsDoc = self::loadXml($relsXml);
        $relsXpath = new DOMXPath($relsDoc);
        $drawingNodes = $relsXpath->query('//*[local-name()="Relationship" and contains(@Type,"/drawing")]');
        if ($drawingNodes === false || $drawingNodes->length === 0) {
            return [];
        }
        $target = (string) $drawingNodes->item(0)->getAttribute('Target');
        $drawingPath = self::normalizeZipPath(dirname($sheetPath), $target);

        $drawingXml = self::readZipEntry($zip, $drawingPath, self::MAX_XML_ENTRY_BYTES);
        if (!is_string($drawingXml)) {
            return [];
        }
        $drawingDoc = self::loadXml($drawingXml);
        $xpath = new DOMXPath($drawingDoc);
        $anchors = $xpath->query('//*[local-name()="twoCellAnchor" or local-name()="oneCellAnchor"]');
        if ($anchors === false) {
            return [];
        }

        $imageRels = self::readDrawingRels($zip, $drawingPath);
        $images = [];
        $imageCount = 0;
        $totalImageBytes = 0;
        foreach ($anchors as $anchor) {
            if ($imageCount >= self::MAX_IMAGE_COUNT) {
                throw ApiException::validation('XLSX 图片数量超过限制');
            }
            $from = $xpath->query('.//*[local-name()="from"]', $anchor)->item(0);
            $blip = $xpath->query('.//*[local-name()="blip"]', $anchor)->item(0);
            if ($from === null || $blip === null) {
                continue;
            }
            $colNode = $xpath->query('.//*[local-name()="col"]', $from)->item(0);
            $rowNode = $xpath->query('.//*[local-name()="row"]', $from)->item(0);
            if ($colNode === null || $rowNode === null) {
                continue;
            }
            $embed = (string) $blip->getAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'embed'
            );
            $mediaPath = $imageRels[$embed] ?? '';
            if ($mediaPath === '') {
                continue;
            }
            $stat = $zip->statName($mediaPath);
            $imageBytes = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
            if ($imageBytes > self::MAX_IMAGE_BYTES) {
                throw ApiException::validation('XLSX 单张图片超过大小限制');
            }
            if ($totalImageBytes + $imageBytes > self::MAX_TOTAL_IMAGE_BYTES) {
                throw ApiException::validation('XLSX 图片总大小超过限制');
            }
            $content = self::readZipEntry($zip, $mediaPath, self::MAX_IMAGE_BYTES);
            if ($content === false) {
                continue;
            }
            $tmpPath = tempnam(sys_get_temp_dir(), 'queryimg');
            if ($tmpPath === false || file_put_contents($tmpPath, $content) === false) {
                continue;
            }
            $images[] = [
                'column' => self::columnLetters((int) $colNode->textContent),
                'row' => (int) $rowNode->textContent + 1,
                'tmp_path' => $tmpPath,
                'mime' => self::detectMime($tmpPath),
                'original_name' => basename($mediaPath),
            ];
            $imageCount++;
            $totalImageBytes += strlen($content);
        }

        return $images;
    }

    /**
     * @return array<string, string>
     */
    private static function readDrawingRels(ZipArchive $zip, string $drawingPath): array
    {
        $relsPath = dirname($drawingPath) . '/_rels/' . basename($drawingPath) . '.rels';
        $xml = self::readZipEntry($zip, $relsPath, self::MAX_XML_ENTRY_BYTES);
        if (!is_string($xml)) {
            return [];
        }
        $doc = self::loadXml($xml);
        $xpath = new DOMXPath($doc);
        $nodes = $xpath->query('//*[local-name()="Relationship"]');
        if ($nodes === false) {
            return [];
        }

        $map = [];
        foreach ($nodes as $node) {
            $id = (string) $node->getAttribute('Id');
            $target = (string) $node->getAttribute('Target');
            if ($id !== '' && $target !== '') {
                $map[$id] = self::normalizeZipPath('xl/drawings', $target);
            }
        }

        return $map;
    }

    private static function readZipEntry(ZipArchive $zip, string $name, int $maxBytes)
    {
        $stat = $zip->statName($name);
        if (is_array($stat) && (int) ($stat['size'] ?? 0) > $maxBytes) {
            throw ApiException::validation('XLSX 文件内容超过大小限制');
        }

        $content = $zip->getFromName($name);
        if (is_string($content) && strlen($content) > $maxBytes) {
            throw ApiException::validation('XLSX 文件内容超过大小限制');
        }

        return $content;
    }

    private static function normalizeZipPath(string $base, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $parts = explode('/', $base . '/' . $target);
        $resolved = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($resolved);
                continue;
            }
            $resolved[] = $part;
        }

        return implode('/', $resolved);
    }

    private static function columnLetters(int $index): string
    {
        $letters = '';
        $index++;
        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $letters = chr(65 + $remainder) . $letters;
            $index = intdiv($index - 1, 26);
        }

        return $letters;
    }

    private static function detectMime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($path);

        return $mime !== '' ? $mime : 'application/octet-stream';
    }
}
