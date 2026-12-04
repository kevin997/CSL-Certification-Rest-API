<?php

namespace App\Support;

use DOMDocument;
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
        $out = $body ? self::render($body, $inline) : '';

        return trim(strip_tags($out)) === '' ? null : $out;
    }

    private static function render(DOMNode $parent, bool $inline): string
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
            $allowed = ['strong', 'em', 'u', 's'];
            if (! $inline) {
                $allowed = [...$allowed, 'p', 'ul', 'ol', 'li', 'blockquote', 'br'];
            }
            if (in_array($name, $allowed, true)) {
                $output .= $name === 'br' ? '<br>' : '<'.$name.'>'.self::render($node, $inline).'</'.$name.'>';
            } else {
                $output .= self::render($node, $inline);
            }
        }

        return $output;
    }
}
