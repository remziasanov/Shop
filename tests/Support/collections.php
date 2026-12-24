<?php

declare(strict_types=1);

use App\Models\Collection;
use App\Settings\ContentSettings;
use Illuminate\Testing\TestResponse;

/**
 * Switches collections on (and sets other content settings).
 *
 * @param  array<string, mixed>  $values
 */
function colEnable(array $values = []): void
{
    $settings = app(ContentSettings::class);

    foreach ($values + ['collections_enabled' => true] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();
}

/**
 * An active rule collection.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $attributes
 */
function colRules(array $rules, array $attributes = []): Collection
{
    return Collection::factory()->active()->rules($rules)->create($attributes);
}

/**
 * An active manual collection with the products in the given order.
 *
 * @param  list<int>  $productIds
 * @param  array<string, mixed>  $attributes
 */
function colManual(array $productIds, array $attributes = []): Collection
{
    $collection = Collection::factory()->active()->create($attributes);

    foreach ($productIds as $position => $id) {
        $collection->products()->attach($id, ['sort_order' => $position + 1]);
    }

    return $collection;
}

function colPage(Collection $collection, string $query = ''): TestResponse
{
    return test()->get(route('collections.show', $collection->slug).$query);
}

/**
 * Names among `$names` that the page lists as cards, in page order.
 *
 * @param  list<string>  $names
 * @return list<string>
 */
function colListed(Collection $collection, array $names, string $query = ''): array
{
    return gpListedNames((string) colPage($collection, $query)->assertOk()->getContent(), $names);
}

/** @return list<array<string, mixed>> the ld+json objects of one type */
function colJsonLd(string $html, string $type): array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $matches);

    return array_values(array_filter(
        array_map(fn (string $json): array => json_decode($json, true), $matches[1]),
        fn (array $data): bool => ($data['@type'] ?? null) === $type,
    ));
}

/** The content of the robots meta tag, or null. */
function colRobots(string $html): ?string
{
    return preg_match('~<meta name="robots" content="([^"]*)"~', $html, $match) === 1 ? $match[1] : null;
}

function colCanonical(string $html): ?string
{
    return preg_match('~<link rel="canonical" href="([^"]*)"~', $html, $match) === 1 ? html_entity_decode($match[1]) : null;
}
