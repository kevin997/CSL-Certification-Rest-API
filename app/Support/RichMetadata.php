<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

final class RichMetadata
{
    public static function sanitize(mixed $value, bool $inline): ?string
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 120000) {
            return null;
        }

        $dom = new DOMDocument;
        $dom->loadHTML('<!doctype html><meta charset="utf-8"><body>'.$value, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $dom->getElementsByTagName('body')->item(0);
        $out = $body ? self::render($body, $inline, false) : '';

        return trim(strip_tags($out)) === '' ? null : $out;
    }

    private static function render(DOMNode $parent, bool $inline, bool $inLink): string
    {
        $output = '';
        foreach ($parent->childNodes as $node) {
            if ($node->nodeType === XML_TEXT_NODE) {
                $output .= htmlspecialchars($node->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                continue;
            }
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            $name = strtolower($node->nodeName);
            if (in_array($name, ['script', 'style', 'svg', 'math', 'iframe', 'object', 'template', 'noscript'], true)) {
                continue;
            }
            $name = ['b' => 'strong', 'i' => 'em', 'strike' => 's', 'del' => 's'][$name] ?? $name;
            if ($name === 'a' && ! $inline && ! $inLink && $node instanceof DOMElement) {
                $href = $node->getAttribute('href');
                if (self::isWebUrl($href)) {
                    $output .= '<a href="'.htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">'
                        .self::render($node, $inline, true).'</a>';

                    continue;
                }
            }
            $allowed = ['strong', 'em', 'u', 's'];
            if (! $inline && ! $inLink) {
                $allowed = [...$allowed, 'p', 'ul', 'ol', 'li', 'blockquote', 'br'];
            }
            if (in_array($name, $allowed, true)) {
                $output .= $name === 'br' ? '<br>' : '<'.$name.'>'.self::render($node, $inline, $inLink).'</'.$name.'>';
            } else {
                $output .= self::render($node, $inline, $inLink);
            }
        }

        return $output;
    }

    private static function isWebUrl(string $href): bool
    {
        if (strlen($href) > 2048 || ! preg_match('~^https?://~i', $href)
            || preg_match('/[^!-~]/', $href) || strpbrk($href, "<>\\\"'\\\\") !== false
            || filter_var($href, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($href);

        return is_array($parts) && ! empty($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass']);
    }
}
