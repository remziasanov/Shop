<?php

declare(strict_types=1);

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * AX-03: helpers over a rendered page with the built-in DOMDocument (D-383).
 */
final class A11yDom
{
    public static function load(string $html): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // libxml reads HTML as Latin-1 unless told otherwise.
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
    }

    /**
     * What a sighted visitor with a mouse can see, as text: the elements with their classes and addresses and the
     * words. Left out are the things AX-02 lets change without a switch: aria-*, role, autocomplete, id / for,
     * tabindex, Alpine / Livewire / data attributes, alt and the elements only a screen reader gets (sr-only).
     * The tags that only name a landmark, and the heading levels, are folded: their look comes from the classes.
     */
    public static function visible(string $html): string
    {
        $document = self::load($html);
        $lines = [];

        foreach (['style', 'body'] as $tag) {
            foreach ($document->getElementsByTagName($tag) as $node) {
                if ($tag === 'style') {
                    $lines[] = 'style: '.trim($node->textContent);
                } else {
                    self::walk($node, 0, $lines);
                }
            }
        }

        $text = implode("\n", $lines)."\n";

        return (string) preg_replace(
            ['/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '/[0-9a-f]{40,64}/', '/home-(cat|bento)-[A-Za-z0-9]{6}/', '/\?id=[0-9a-f]+/'],
            ['uuid', 'hash', 'home-$1-ID', '?id=X'],
            $text,
        );
    }

    /**
     * @param  list<string>  $lines
     */
    private static function walk(DOMNode $node, int $depth, array &$lines): void
    {
        if ($node instanceof DOMText) {
            $text = trim((string) preg_replace('/\s+/u', ' ', $node->textContent));

            if ($text !== '') {
                $lines[] = str_repeat(' ', $depth).'"'.$text.'"';
            }

            return;
        }

        if (! $node instanceof DOMElement || in_array($node->tagName, ['script', 'style', 'title'], true)) {
            return;
        }

        $classes = preg_split('/\s+/', trim($node->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (in_array('sr-only', $classes, true)) {
            return;
        }

        $tag = match (true) {
            in_array($node->tagName, ['div', 'nav', 'header', 'footer', 'section', 'aside', 'article', 'main'], true) => 'box',
            preg_match('/^h[1-6]$/', $node->tagName) === 1 => 'h',
            default => $node->tagName,
        };

        $attributes = [];

        foreach (['class', 'href', 'src', 'srcset', 'type', 'value', 'placeholder', 'title', 'style', 'hidden', 'disabled', 'checked', 'x-cloak', 'x-show', 'open'] as $name) {
            if ($node->hasAttribute($name) && ! ($name === 'value' && in_array($node->getAttribute('name'), ['_token', 'form_token'], true))) {
                $attributes[] = $name.'="'.trim((string) preg_replace('/\s+/u', ' ', $node->getAttribute($name))).'"';
            }
        }

        $lines[] = str_repeat(' ', $depth).'<'.$tag.($attributes === [] ? '' : ' '.implode(' ', $attributes)).'>';

        foreach ($node->childNodes as $child) {
            self::walk($child, $depth + 1, $lines);
        }
    }
}
