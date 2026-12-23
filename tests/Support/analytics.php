<?php

declare(strict_types=1);

use App\Settings\LegalSettings;
use App\Settings\MarketingSettings;

/**
 * A counter that is printed in tests, with a fake number.
 *
 * @param  array<string, mixed>  $values
 */
function metrika(array $values = [], bool $banner = true): void
{
    config(['shop.metrika_any_environment' => true]);

    $settings = app(MarketingSettings::class);

    foreach (['metrika_enabled' => true, 'metrika_counter_id' => '12345678', ...$values] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    $legal = app(LegalSettings::class);
    $legal->cookie_banner_enabled = $banner;
    $legal->save();
}

/**
 * The decoded `data-ec` blocks of a page.
 *
 * @return list<array{kind: string, goal: string|null, data: array<string, mixed>|null, raw: string}>
 */
function ecBlocks(string $html): array
{
    preg_match_all('/<script type="application\/json" data-ec="([a-z]+)"(?: data-ec-goal="([a-z_]+)")?>(.*?)<\/script>/s', $html, $matches, PREG_SET_ORDER);

    return array_map(fn (array $match): array => [
        'kind' => $match[1],
        'goal' => $match[2] !== '' ? $match[2] : null,
        'data' => json_decode($match[3], true),
        'raw' => $match[3],
    ], $matches);
}

/**
 * How often a value stands in the page outside every `ym-hide-content` block: in a text or in any attribute, the Livewire
 * snapshots included.
 *
 * @return list<string> the tags that hold it
 */
function outsideHiddenBlocks(string $html, string $value): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $found = [];

    foreach ((new DOMXPath($document))->query('//*') ?: [] as $element) {
        $own = '';

        foreach ($element->attributes ?? [] as $attribute) {
            $own .= ' '.$attribute->value;
        }

        foreach ($element->childNodes as $child) {
            $own .= $child instanceof DOMText ? $child->textContent : '';
        }

        if (! str_contains($own, $value)) {
            continue;
        }

        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if (preg_match('/(^|\s)ym-hide-content(\s|$)/', $node->getAttribute('class')) === 1) {
                continue 2;
            }
        }

        $found[] = $element->nodeName;
    }

    return $found;
}
