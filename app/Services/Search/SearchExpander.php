<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Models\SearchSynonym;
use Illuminate\Support\Facades\Cache;

/**
 * Applies the synonym groups to a search phrase at query time (SR-03). `products.search_text` is never changed: every
 * word of the phrase becomes "the word OR any of its synonyms", so «every word must match» (D-019) stays.
 */
final class SearchExpander
{
    /** The most `LIKE` conditions one search may produce. */
    public const MAX_CONDITIONS = 24;

    public const CACHE_KEY = 'search:synonyms';

    public function __construct(private readonly SearchNormalizer $normalizer) {}

    /**
     * Drops the cached map; called whenever a group changes.
     */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * `words`: one list of alternatives per word of the phrase (the word itself first), all lists must match.
     * `phrases`: whole-phrase alternatives, any of which matches on its own (the phrase of several words is a group entry).
     * Both together hold at most {@see MAX_CONDITIONS} terms; extensions beyond the cap are dropped.
     *
     * @return array{words: list<list<string>>, phrases: list<string>}
     */
    public function expand(string $term): array
    {
        $words = array_slice($this->normalizer->words($term), 0, self::MAX_CONDITIONS);
        $groups = array_map(fn (string $word): array => [$word], $words);
        $phrases = [];

        if ($words === []) {
            return ['words' => [], 'phrases' => []];
        }

        $map = $this->map();
        $left = self::MAX_CONDITIONS - count($words);

        // A one-word phrase is covered by the word alternatives below.
        if (count($words) > 1) {
            foreach ($map[$this->normalizer->normalize($term)] ?? [] as $phrase) {
                if ($left === 0) {
                    break;
                }

                $phrases[] = $phrase;
                $left--;
            }
        }

        // Round robin, so that one long group does not take the whole budget from the other words.
        for ($position = 0; $left > 0; $position++) {
            $added = false;

            foreach ($words as $index => $word) {
                $synonym = $map[$word][$position] ?? null;

                if ($synonym !== null && $left > 0) {
                    $groups[$index][] = $synonym;
                    $left--;
                    $added = true;
                }
            }

            if (! $added) {
                break;
            }
        }

        return ['words' => $groups, 'phrases' => $phrases];
    }

    /**
     * Entry => the other entries of its active group. Cached forever, so a search costs no query (NF-67).
     *
     * @return array<string, list<string>>
     */
    public function map(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function (): array {
            $map = [];

            foreach (SearchSynonym::query()->where('is_active', true)->orderBy('id')->get() as $group) {
                $entries = array_values(array_unique(array_filter(
                    array_map(fn (mixed $word): string => $this->normalizer->normalize((string) $word), $group->words),
                    fn (string $word): bool => $word !== '',
                )));

                foreach ($entries as $entry) {
                    $others = array_values(array_diff($entries, [$entry]));
                    $map[$entry] = array_values(array_unique(array_merge($map[$entry] ?? [], $others)));
                }
            }

            return $map;
        });
    }
}
