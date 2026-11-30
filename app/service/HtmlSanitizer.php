<?php

declare(strict_types=1);

namespace app\service;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

final class HtmlSanitizer
{
    private const ALLOWED_TAGS = [
        'p', 'strong', 'b', 'em', 'u', 'span', 'a', 'ul', 'ol', 'li',
        'br', 'h3', 'h4', 'h5', 'blockquote', 'img',
    ];

    private const DROP_TAGS = [
        'script', 'iframe', 'object', 'embed', 'form', 'input', 'button',
        'textarea', 'select', 'option', 'style', 'link', 'meta', 'base',
        'svg', 'math', 'video', 'audio', 'source', 'frame', 'frameset',
        'applet', 'noscript', 'template',
    ];

    public static function clean(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }
        if (!str_contains($html, '<')) {
            return $html;
        }

        $previous = libxml_use_internal_errors(true);
        $source = new DOMDocument();
        $source->loadHTML(
            '<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $output = new DOMDocument('1.0', 'UTF-8');
        $body = $source->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return '';
        }

        $cleaned = '';
        foreach (iterator_to_array($body->childNodes) as $node) {
            $sanitized = self::sanitizeNode($node, $output);
            if ($sanitized !== null) {
                $cleaned .= (string) $output->saveHTML($sanitized);
            }
        }

        return $cleaned;
    }

    /**
     * 答题端富文本只允许通过附件 ID 引用图片，不能裸写 /uploads/ 路径。
     */
    public static function cleanAnswer(?string $html): string
    {
        $clean = self::clean($html);
        if ($clean === '' || !str_contains($clean, '<img')) {
            return $clean;
        }

        $previous = libxml_use_internal_errors(true);
        $source = new DOMDocument();
        $source->loadHTML(
            '<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $clean . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $source->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return '';
        }
        foreach (iterator_to_array($body->getElementsByTagName('img')) as $image) {
            if (!$image->hasAttribute('data-attachment-id')) {
                if ($image->parentNode !== null) {
                    $image->parentNode->removeChild($image);
                }
                continue;
            }
            $image->removeAttribute('src');
        }

        $output = new DOMDocument('1.0', 'UTF-8');
        $result = '';
        foreach (iterator_to_array($body->childNodes) as $node) {
            $imported = $output->importNode($node, true);
            if ($imported !== false) {
                $result .= (string) $output->saveHTML($imported);
            }
        }

        return $result;
    }

    private static function sanitizeNode(DOMNode $node, DOMDocument $output): ?DOMNode
    {
        if ($node instanceof DOMText) {
            $value = (string) $node->nodeValue;

            return $value === '' ? null : $output->createTextNode($value);
        }
        if ($node->nodeType === XML_COMMENT_NODE || $node->nodeType === XML_PI_NODE) {
            return null;
        }
        if (!$node instanceof DOMElement) {
            return null;
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP_TAGS, true)) {
            return null;
        }

        if (!in_array($tag, self::ALLOWED_TAGS, true)) {
            $fragment = $output->createDocumentFragment();
            foreach (iterator_to_array($node->childNodes) as $child) {
                $sanitized = self::sanitizeNode($child, $output);
                if ($sanitized !== null) {
                    $fragment->appendChild($sanitized);
                }
            }

            return $fragment;
        }

        $element = $output->createElement($tag);
        foreach (iterator_to_array($node->attributes) as $attribute) {
            $name = strtolower($attribute->nodeName);
            if (str_starts_with($name, 'on')) {
                continue;
            }
            $value = (string) $attribute->nodeValue;

            if ($tag === 'a' && $name === 'href') {
                if (self::safeHref($value)) {
                    $element->setAttribute('href', $value);
                }
                continue;
            }
            if ($tag === 'img' && $name === 'src') {
                if (self::safeImageSrc($value)) {
                    $element->setAttribute('src', $value);
                }
                continue;
            }
            if ($tag === 'img' && $name === 'data-attachment-id') {
                if (ctype_digit($value) && (int) $value > 0) {
                    $element->setAttribute('data-attachment-id', (string) (int) $value);
                }
                continue;
            }
            if ($name === 'style') {
                $style = self::safeStyle($value);
                if ($style !== '') {
                    $element->setAttribute('style', $style);
                }
            }
        }

        if ($tag === 'img' && !$element->hasAttribute('src') && !$element->hasAttribute('data-attachment-id')) {
            return null;
        }

        foreach (iterator_to_array($node->childNodes) as $child) {
            $sanitized = self::sanitizeNode($child, $output);
            if ($sanitized !== null) {
                $element->appendChild($sanitized);
            }
        }

        return $element;
    }

    private static function safeHref(string $url): bool
    {
        $url = preg_replace('/[\x00-\x1F\x7F]/', '', $url) ?? '';
        if ($url === '' || str_starts_with($url, '//')) {
            return false;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https', 'mailto'], true);
    }

    private static function safeImageSrc(string $src): bool
    {
        $src = preg_replace('/[\x00-\x1F\x7F]/', '', $src) ?? '';

        return str_starts_with($src, '/uploads/')
            && !str_starts_with($src, '//')
            && !str_contains($src, '..');
    }

    private static function safeStyle(string $style): string
    {
        if ($style === '') {
            return '';
        }

        $safe = [];
        foreach (explode(';', $style) as $declaration) {
            if (!str_contains($declaration, ':')) {
                continue;
            }
            [$property, $value] = explode(':', $declaration, 2);
            $property = strtolower(trim($property));
            $value = trim($value);
            if (!in_array($property, ['color', 'background-color', 'font-size', 'text-align'], true)) {
                continue;
            }
            if (preg_match('/expression\s*\(|url\s*\(|@import|behavior|\\\\|[<>]/i', $value)) {
                continue;
            }
            if (!self::safeStyleValue($property, $value)) {
                continue;
            }
            $safe[] = $property . ': ' . $value;
        }

        return implode('; ', $safe);
    }

    private static function safeStyleValue(string $property, string $value): bool
    {
        if ($property === 'text-align') {
            return in_array(strtolower($value), ['left', 'right', 'center', 'justify'], true);
        }
        if ($property === 'font-size') {
            return (bool) preg_match('/^(?:\d+(?:\.\d+)?(?:px|em|rem|%|pt)|small|medium|large|smaller|larger)$/i', $value);
        }

        return (bool) preg_match(
            '/^(?:#[0-9a-f]{3,8}|[a-z]+|rgba?\(\s*\d+\s*,\s*\d+\s*,\s*\d+(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\))$/i',
            $value
        );
    }
}
