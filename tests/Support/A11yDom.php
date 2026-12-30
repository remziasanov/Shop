<?php

declare(strict_types=1);

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * AX-03: helpers over a rendered page with the built-in DOMDocument (D-383).
 */
final class A11yDom
{
    public static function load(string $html): DOMDocument
    {
        // libxml before 2.14 has no HTML5 tokenizer: an attribute name that starts with `@` (Alpine's `@click`) throws
        // it off, and it then turns the rest of the tag into made-up attributes (`open=""`) or text. The event handlers
        // are never seen and no style selects on them, so they are taken out first: every libxml then reads the page
        // the same way (Ubuntu 24.04 ships 2.9, the CI runner 2.15).
        $html = (string) preg_replace('/\s@[\w.:-]+=(?:"[^"]*"|\'[^\']*\')/', '', $html);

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
     * tabindex, Alpine / Livewire / data attributes, alt and the elements only a screen reader gets (sr-only) —
     * except the attributes the styles of the shop select on (see {@see styledAttributes()}), which change the look.
     * The tags that only name a landmark, and the heading levels, are folded: their look comes from the classes.
     */
    public static function visible(string $html): string
    {
        $document = self::load($html);
        $lines = [];

        if ($document->documentElement instanceof DOMElement && ($styled = self::styled($document->documentElement)) !== []) {
            $lines[] = 'html: '.implode(' ', $styled);
        }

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

        foreach (['class', ':class', 'x-bind:class', 'x-text', 'href', 'src', 'srcset', 'width', 'height', 'type', 'value', 'placeholder', 'title', 'style', 'hidden', 'disabled', 'checked', 'x-cloak', 'x-show', 'open'] as $name) {
            if ($node->hasAttribute($name) && ! ($name === 'value' && in_array($node->getAttribute('name'), ['_token', 'form_token'], true))) {
                $value = trim((string) preg_replace('/\s+/u', ' ', $node->getAttribute($name)));

                // Database ids in the values of choices and hidden fields are not seen, and differ between databases.
                if ($name === 'value' && ($node->tagName === 'option' || in_array($node->getAttribute('type'), ['hidden', 'radio', 'checkbox'], true))) {
                    $value = (string) preg_replace('/\d+$/', '#', $value);
                }

                $attributes[] = $name.'="'.$value.'"';
            }
        }

        $attributes = [...$attributes, ...self::styled($node)];

        $lines[] = str_repeat(' ', $depth).'<'.$tag.($attributes === [] ? '' : ' '.implode(' ', $attributes)).'>';

        foreach ($node->childNodes as $child) {
            self::walk($child, $depth + 1, $lines);
        }
    }

    /**
     * The `data-*`, `aria-*` and `role` attributes of an element that the styles select on.
     *
     * @return list<string>
     */
    private static function styled(DOMElement $element): array
    {
        $found = [];

        foreach (self::styledAttributes() as $name => $values) {
            if (! $element->hasAttribute($name)) {
                continue;
            }

            $value = trim((string) preg_replace('/\s+/u', ' ', $element->getAttribute($name)));

            if ($values === null || in_array($value, $values, true)) {
                $found[] = $name.'="'.$value.'"';
            }
        }

        return $found;
    }

    /**
     * Read from the stylesheets and the classes that write CSS, so that a new selector is compared without a change
     * here. For `data-*` every value counts (null); for `aria-*` and `role` only the values selected on, unless a
     * selector takes any.
     *
     * @return array<string, list<string>|null> attribute => values
     */
    public static function styledAttributes(): array
    {
        static $attributes = null;

        if ($attributes !== null) {
            return $attributes;
        }

        // The fixtures are recorded on main (UPDATE_A11Y_SNAPSHOTS=1) but must hold the attributes this branch selects on:
        // there A11Y_STYLES_FROM names the root of this branch.
        $root = getenv('A11Y_STYLES_FROM') ?: dirname(__DIR__, 2);
        $sources = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/css', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'css') {
                $sources[] = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($file->getPathname()));
            }
        }

        // The inline <style> blocks of the storefront templates select on attributes too.
        foreach (['storefront', 'livewire/storefront', 'components/storefront'] as $directory) {
            if (! is_dir($root.'/resources/views/'.$directory)) {
                continue;
            }

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/views/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
                preg_match_all('~<style\b[^>]*>(.*?)</style>~s', (string) file_get_contents($file->getPathname()), $blocks);
                $sources = [...$sources, ...$blocks[1]];
            }
        }

        foreach (glob($root.'/app/Services/Themes/*Css*.php') ?: [] as $file) {
            $sources[] = php_strip_whitespace($file);
        }

        $css = implode("\n", $sources);
        $attributes = [];

        preg_match_all('/\[\s*(data-[\w-]+)/', $css, $data);

        foreach ($data[1] as $name) {
            $attributes[$name] = null;
        }

        preg_match_all('/\[\s*(aria-[\w-]+|role)\s*(?:=\s*\\\\?[\'"]?([\w-]+))?/', $css, $aria, PREG_SET_ORDER);

        foreach ($aria as $match) {
            $name = $match[1];
            $value = $match[2] ?? null;

            if ($value === null || (array_key_exists($name, $attributes) && $attributes[$name] === null)) {
                $attributes[$name] = null;
            } else {
                $attributes[$name] = array_values(array_unique([...($attributes[$name] ?? []), $value]));
            }
        }

        ksort($attributes);

        return $attributes;
    }

    /**
     * AX-03: the problems of one full page. `$exceptions` are `rule selector` prefixes that are allowed, each with a
     * reason written at the call site.
     *
     * @return list<string>
     */
    public static function lint(string $html, bool $page = true, bool $skipLink = true): array
    {
        $document = self::load($html);
        $xpath = new DOMXPath($document);
        $problems = [];
        $ids = [];

        foreach (self::elements($xpath, '//*[@id]') as $element) {
            $ids[$element->getAttribute('id')][] = $element;
        }

        foreach ($ids as $id => $found) {
            if (count($found) > 1) {
                $problems[] = 'duplicate-id #'.$id;
            }
        }

        foreach (['aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-activedescendant'] as $attribute) {
            foreach (self::elements($xpath, '//*[@'.$attribute.']') as $element) {
                foreach (preg_split('/\s+/', trim($element->getAttribute($attribute)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
                    if (! isset($ids[$id])) {
                        $problems[] = 'broken-reference '.$attribute.'="'.$id.'" on '.self::describe($element);
                    }
                }
            }
        }

        foreach (self::elements($xpath, '//label[@for]') as $label) {
            if (! isset($ids[$label->getAttribute('for')])) {
                $problems[] = 'broken-reference for="'.$label->getAttribute('for').'"';
            }
        }

        foreach (self::elements($xpath, '//img') as $image) {
            if (! $image->hasAttribute('alt') && ! $image->hasAttribute(':alt') && ! $image->hasAttribute('x-bind:alt')) {
                $problems[] = 'img-without-alt '.self::describe($image);
            }
        }

        foreach (self::elements($xpath, '//input|//select|//textarea') as $field) {
            $type = strtolower($field->getAttribute('type'));

            if (in_array($type, ['hidden', 'submit', 'button', 'reset', 'image'], true) || self::isHiddenTrap($field)) {
                continue;
            }

            if (! self::isLabelled($field, $xpath, $ids)) {
                $problems[] = 'field-without-name '.self::describe($field);
            }

            if (($expected = self::personalField($field)) !== null && ! $field->hasAttribute('autocomplete')) {
                $problems[] = 'field-without-autocomplete ('.$expected.') '.self::describe($field);
            }

            if ($field->getAttribute('aria-invalid') === 'true' && self::describedText($field, 'aria-describedby', $ids) === '') {
                $problems[] = 'invalid-field-without-message '.self::describe($field);
            }

            if ($field->getAttribute('id') !== '' && isset($ids[$field->getAttribute('id').'-error']) && $field->getAttribute('aria-invalid') !== 'true') {
                $problems[] = 'error-without-aria-invalid '.self::describe($field);
            }
        }

        foreach (self::elements($xpath, '//button|//a[@href]|//summary|//*[@role="button"]') as $control) {
            if ($control->getAttribute('aria-hidden') !== 'true' && self::name($control, $ids) === '' && ! self::hasDynamicName($control)) {
                $problems[] = 'control-without-name '.self::describe($control);
            }
        }

        foreach (self::elements($xpath, '//a[@target="_blank"]') as $link) {
            if (! str_contains($link->getAttribute('rel'), 'noopener')) {
                $problems[] = 'new-tab-without-noopener '.self::describe($link);
            }

            if (! str_contains(mb_strtolower(self::name($link, $ids)), 'в новой вкладке') && ! self::hasDynamicName($link)) {
                $problems[] = 'new-tab-not-announced '.self::describe($link);
            }
        }

        foreach (self::elements($xpath, '//*[@role="dialog" or @role="alertdialog"]') as $dialog) {
            if (trim($dialog->getAttribute('aria-label')) === '' && self::describedText($dialog, 'aria-labelledby', $ids) === '') {
                $problems[] = 'dialog-without-name '.self::describe($dialog);
            }
        }

        foreach (self::elements($xpath, '//input[@type="radio"]') as $radio) {
            if (! self::inNamedGroup($radio, $ids)) {
                $problems[] = 'radio-outside-named-group '.self::describe($radio);
            }
        }

        foreach (self::elements($xpath, '//table') as $table) {
            if ($table->getAttribute('role') !== 'presentation' && $xpath->query('.//th', $table)->length === 0) {
                $problems[] = 'table-without-th '.self::describe($table);
            }
        }

        foreach (self::elements($xpath, '//*[@tabindex]') as $element) {
            if ((int) $element->getAttribute('tabindex') > 0) {
                $problems[] = 'positive-tabindex '.self::describe($element);
            }
        }

        foreach (self::elements($xpath, '//*[@aria-hidden="true"]') as $element) {
            $focusable = $xpath->query('self::a[@href]|self::button|self::input[not(@type="hidden")]|self::select|.//a[@href]|.//button|.//input[not(@type="hidden")]|.//select', $element);

            foreach ($focusable === false ? [] : $focusable as $inner) {
                if ($inner instanceof DOMElement && $inner->getAttribute('tabindex') !== '-1' && ! self::isHiddenTrap($inner)) {
                    $problems[] = 'focusable-in-aria-hidden '.self::describe($inner);
                }
            }
        }

        return $page ? [...self::pageProblems($document, $xpath, $ids, $skipLink), ...$problems] : $problems;
    }

    /**
     * @param  array<string, list<DOMElement>>  $ids
     * @return list<string>
     */
    private static function pageProblems(DOMDocument $document, DOMXPath $xpath, array $ids, bool $skipLink): array
    {
        $problems = [];
        $root = $document->documentElement;

        if ($root === null || $root->getAttribute('lang') !== 'ru') {
            $problems[] = 'html-without-lang';
        }

        $title = $xpath->query('//head/title');

        if ($title === false || $title->length === 0 || trim((string) $title->item(0)?->textContent) === '') {
            $problems[] = 'empty-title';
        }

        $mains = $xpath->query('//main');

        if ($mains === false || $mains->length !== 1) {
            $problems[] = 'main-count '.($mains === false ? 0 : $mains->length);
        }

        $first = $xpath->query('//body//a[@href]|//body//button|//body//input[not(@type="hidden")]|//body//select|//body//textarea');
        $link = $first === false ? null : $first->item(0);

        if ($skipLink && (! $link instanceof DOMElement || $link->getAttribute('href') !== '#content' || ! isset($ids['content']))) {
            $problems[] = 'no-skip-link-first';
        }

        // Windows that open over the page have a heading of their own level.
        $level = 0;
        $ones = 0;

        foreach (self::elements($xpath, '//body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]') as $heading) {
            $current = (int) substr($heading->tagName, 1);
            $ones += $current === 1 ? 1 : 0;

            if (self::insideDialog($heading)) {
                continue;
            }

            if ($current > max($level, 1) + 1) {
                $problems[] = 'heading-gap h'.$level.' -> '.self::describe($heading);
            }

            $level = $current;
        }

        if ($ones !== 1) {
            $problems[] = 'h1-count '.$ones;
        }

        $labels = [];

        foreach (self::elements($xpath, '//nav') as $nav) {
            $label = trim($nav->getAttribute('aria-label')) ?: self::describedText($nav, 'aria-labelledby', $ids);

            if ($label === '') {
                $problems[] = 'nav-without-label '.self::describe($nav);
            }

            $labels[] = $label;
        }

        foreach (array_count_values(array_filter($labels)) as $label => $count) {
            if ($count > 1) {
                $problems[] = 'nav-label-repeated «'.$label.'»';
            }
        }

        return $problems;
    }

    /**
     * @return list<DOMElement>
     */
    public static function elements(DOMXPath $xpath, string $query): array
    {
        $found = [];
        $nodes = $xpath->query($query);

        foreach ($nodes === false ? [] : $nodes as $node) {
            if ($node instanceof DOMElement) {
                $found[] = $node;
            }
        }

        return $found;
    }

    /**
     * The accessible name, as far as the markup tells it: aria-labelledby, aria-label, the words (without aria-hidden
     * parts, with image alternatives), the value of a button input. `title` alone does not count (AX-04).
     *
     * @param  array<string, list<DOMElement>>  $ids
     */
    public static function name(DOMElement $element, array $ids): string
    {
        $labelledby = self::describedText($element, 'aria-labelledby', $ids);

        if ($labelledby !== '') {
            return $labelledby;
        }

        if (trim($element->getAttribute('aria-label')) !== '') {
            return trim($element->getAttribute('aria-label'));
        }

        return trim((string) preg_replace('/\s+/u', ' ', self::text($element)));
    }

    private static function text(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->textContent;
        }

        if (! $node instanceof DOMElement || $node->getAttribute('aria-hidden') === 'true' || in_array($node->tagName, ['script', 'style'], true)) {
            return '';
        }

        if ($node->tagName === 'img') {
            return ' '.$node->getAttribute('alt').' ';
        }

        if ($node->getAttribute('aria-label') !== '' && $node->getAttribute('role') === 'img') {
            return ' '.$node->getAttribute('aria-label').' ';
        }

        $text = '';

        foreach ($node->childNodes as $child) {
            $text .= self::text($child);
        }

        return $text;
    }

    /** Alpine or Livewire writes the text in the browser. */
    private static function hasDynamicName(DOMElement $element): bool
    {
        foreach ([$element, ...iterator_to_array($element->getElementsByTagName('*'))] as $node) {
            foreach (['x-text', 'x-html', 'x-bind:aria-label', ':aria-label', 'x-bind:alt', ':alt'] as $attribute) {
                if ($node->hasAttribute($attribute)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<DOMElement>>  $ids
     */
    private static function describedText(DOMElement $element, string $attribute, array $ids): string
    {
        $text = '';

        foreach (preg_split('/\s+/', trim($element->getAttribute($attribute)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
            foreach ($ids[$id] ?? [] as $target) {
                $text .= ' '.$target->textContent.($target->hasAttribute('x-text') ? 'x' : '');
            }
        }

        return trim($text);
    }

    /**
     * @param  array<string, list<DOMElement>>  $ids
     */
    private static function isLabelled(DOMElement $field, DOMXPath $xpath, array $ids): bool
    {
        if (trim($field->getAttribute('aria-label')) !== '' || self::describedText($field, 'aria-labelledby', $ids) !== ''
            || $field->hasAttribute('x-bind:aria-label') || $field->hasAttribute(':aria-label')) {
            return true;
        }

        for ($parent = $field->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if ($parent->tagName === 'label') {
                return self::name($parent, $ids) !== '' || self::hasDynamicName($parent);
            }
        }

        $id = $field->getAttribute('id');

        if ($id === '') {
            return $field->hasAttribute('x-bind:id') || $field->hasAttribute(':id');
        }

        foreach (self::elements($xpath, '//label') as $label) {
            if ($label->getAttribute('for') === $id && (self::name($label, $ids) !== '' || self::hasDynamicName($label))) {
                return true;
            }
        }

        return false;
    }

    /** The honeypot of the public forms: off screen, hidden from assistive technology and from the tab order. */
    private static function isHiddenTrap(DOMElement $field): bool
    {
        return $field->getAttribute('name') === 'website' || $field->getAttribute('wire:model') === 'website';
    }

    private static function personalField(DOMElement $field): ?string
    {
        if ($field->tagName !== 'input' || in_array($field->getAttribute('type'), ['checkbox', 'radio', 'file', 'search', 'number', 'date'], true)) {
            return null;
        }

        $key = $field->getAttribute('name') ?: $field->getAttribute('wire:model') ?: $field->getAttribute('wire:model.live');

        return preg_match('/(^|[._\[])(name|email|phone|address|postal_code|postal|city|region|company_name|password|password_confirmation|current_password)(\]|$)/', $key, $match) === 1 ? $match[2] : null;
    }

    /**
     * @param  array<string, list<DOMElement>>  $ids
     */
    private static function inNamedGroup(DOMElement $field, array $ids): bool
    {
        for ($parent = $field->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if ($parent->tagName === 'fieldset' && $parent->getElementsByTagName('legend')->length > 0) {
                return true;
            }

            if (in_array($parent->getAttribute('role'), ['group', 'radiogroup'], true)
                && (trim($parent->getAttribute('aria-label')) !== '' || self::describedText($parent, 'aria-labelledby', $ids) !== '' || $parent->hasAttribute(':aria-label') || $parent->hasAttribute('x-bind:aria-label'))) {
                return true;
            }
        }

        return false;
    }

    private static function insideDialog(DOMElement $element): bool
    {
        for ($parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if (in_array($parent->getAttribute('role'), ['dialog', 'alertdialog'], true)) {
                return true;
            }
        }

        return false;
    }

    public static function describe(DOMElement $element): string
    {
        $out = $element->tagName;

        foreach (['id', 'name', 'type', 'wire:model', 'wire:model.live', 'href', 'class'] as $attribute) {
            if ($element->getAttribute($attribute) !== '') {
                $out .= ' '.$attribute.'="'.mb_substr($element->getAttribute($attribute), 0, 60).'"';
            }
        }

        return $out;
    }
}
