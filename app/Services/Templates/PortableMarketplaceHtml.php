<?php

namespace App\Services\Templates;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Validation\ValidationException;

final class PortableMarketplaceHtml
{
    private const TAGS = ['p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'strong', 'em', 'br', 'blockquote', 'pre', 'code', 'a'];

    // Exact public reference URLs reviewed for the first BootCamps collection.
    // Do not allow arbitrary paths, redirects, query values or tenant URLs.
    private const PUBLIC_REFERENCES = [
        'https://www.who.int/news-room/fact-sheets/detail/road-traffic-injuries',
        'https://www.france-education-international.fr/test/tcf-tout-public?langue=fr',
        'https://www.france-education-international.fr/en/diplome/delf-tout-public/niveau-b2',
        'https://ielts.org/take-a-test/test-types/ielts-academic-test',
        'https://www.ets.org/toefl/test-takers/ibt/about/content.html?version=after-jan-2026',
        'https://www.facebook.com/business/ads/ad-objectives',
    ];

    public function copy(string $content): string
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $parsed = $doc->loadHTML(
                '<!doctype html><html><head><meta charset="utf-8"></head><body>'.$content.'</body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
            $body = $doc->getElementsByTagName('body')->item(0);
            if (! $parsed || ! $body instanceof DOMElement || $body->hasAttributes()) {
                $this->deny();
            }

            $html = '';
            foreach ($body->childNodes as $child) {
                $this->check($child);
                $encoded = $doc->saveHTML($child);
                if ($encoded === false) {
                    $this->deny();
                }
                $html .= $encoded;
            }

            // Re-serialize only reviewed nodes. Never return the original HTML
            // fragment, parser-generated head nodes or anything outside the body.
            if (trim($html) === '') {
                $this->deny();
            }

            return $html;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function check(DOMNode $node): void
    {
        if ($node instanceof DOMText) {
            return;
        }

        if (! $node instanceof DOMElement || ! in_array($node->tagName, self::TAGS, true)) {
            $this->deny();
        }

        if ($node->tagName === 'a') {
            $url = $node->getAttribute('href');
            if ($node->attributes->length !== 1 || ! in_array($url, self::PUBLIC_REFERENCES, true)) {
                $this->deny();
            }
        } elseif ($node->hasAttributes()) {
            $this->deny();
        }

        foreach ($node->childNodes as $child) {
            $this->check($child);
        }
    }

    private function deny(): never
    {
        throw ValidationException::withMessages(['template' => 'The template references content that cannot be imported.']);
    }
}
