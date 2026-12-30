<?php

declare(strict_types=1);

/*
 * The «nothing changed while off» comparisons of the storefront pages: the whole page, with only the values that differ
 * between two runs masked. Of a Livewire component the name, the values of its snapshot and the names of its effects
 * are kept, so a new property, a changed value or a new effect fails the test.
 *
 * The fixtures hold the «before the stage» guarantee only through what they were compared with when they were recorded.
 * When they are recorded again, read the diff: `<main>` and the snapshot values must stay untouched, otherwise that
 * guarantee is lost.
 */

function offStatePage(string $page): string
{
    $states = [];
    $html = (string) preg_replace_callback('/wire:snapshot="([^"]*)"/', function (array $match) use (&$states): string {
        $snapshot = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        $states[] = $snapshot['memo']['name'].': '.json_encode($snapshot['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return 'wire:snapshot=""';
    }, $page);
    $html = (string) preg_replace_callback('/wire:effects="([^"]*)"/', function (array $match): string {
        $effects = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);

        return 'wire:effects="'.implode(',', array_keys($effects)).'"';
    }, $html);
    $html .= "\n".implode("\n", $states)."\n";

    return (string) preg_replace(
        [
            '/wire:id="[^"]*"/', '/promo-input-\w+/', '/lw(-\d+)+/', '/eyJpdiI6[\w=+\/]+/', '/(name="_token" value=)"[^"]*"/',
            '/(name="csrf-token" content=)"[^"]*"/', '/(data-csrf=)"[^"]*"/', '/data-wl-owner="\w+"/', '/[0-9a-f]{40,64}/',
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/',
            // The address and the version of the Livewire script follow the application key and the package version.
            '/livewire-[0-9a-f]{8}/', '/(livewire(?:\.min|\.csp)?(?:\.min)?\.js\?id=)\w+/',
        ],
        ['wire:id=""', 'promo-input', 'lw', 'token', '$1""', '$1""', '$1""', 'data-wl-owner=""', 'hash', 'uuid', 'livewire-app', '$1version'],
        $html,
    );
}

/**
 * Livewire builds loop keys from a per-process counter and the view path: the same page renders other keys. Snapshot
 * values keyed by a row id (`shownTargets`) follow the auto-increment, which MySQL does not reset between tests.
 */
function offStateKeys(string $html): string
{
    return (string) preg_replace(['/wire:key="lw[^"]*"/', '/"\d+":/'], ['wire:key="lw"', '"id":'], $html);
}
