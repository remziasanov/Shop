<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Enums\AuditAction;
use App\Models\SearchSynonym;
use App\Services\Users\AuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Rules and journal of the synonym groups (SR-01, SR-02).
 */
final class SearchSynonymService
{
    public const MAX_GROUPS = 300;

    public const MIN_ENTRIES = 2;

    public const MAX_ENTRIES = 10;

    public const MIN_LENGTH = 2;

    public const MAX_LENGTH = 40;

    public const MAX_WORDS = 3;

    public function __construct(
        private readonly SearchNormalizer $normalizer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Normalized distinct entries without the empty ones.
     *
     * @param  array<mixed>  $words
     * @return list<string>
     */
    public function normalizeWords(array $words): array
    {
        $normalized = array_map(fn (mixed $word): string => is_scalar($word) ? $this->normalizer->normalize((string) $word) : '', $words);

        return array_values(array_unique(array_filter($normalized, fn (string $word): bool => $word !== '')));
    }

    /**
     * Why these entries cannot be saved as a group, or null when they can.
     *
     * @param  array<mixed>  $words
     */
    public function error(array $words, ?SearchSynonym $group = null): ?string
    {
        $words = $this->normalizeWords($words);

        if (count($words) < self::MIN_ENTRIES || count($words) > self::MAX_ENTRIES) {
            return __('search_admin.synonyms.errors.count', ['min' => self::MIN_ENTRIES, 'max' => self::MAX_ENTRIES]);
        }

        foreach ($words as $word) {
            $length = mb_strlen($word);

            if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH || count(explode(' ', $word)) > self::MAX_WORDS) {
                return __('search_admin.synonyms.errors.entry', ['word' => $word, 'min' => self::MIN_LENGTH, 'max' => self::MAX_LENGTH, 'words' => self::MAX_WORDS]);
            }
        }

        $others = SearchSynonym::query()->when($group?->exists, fn ($query) => $query->whereKeyNot($group->getKey()))->get(['id', 'words']);

        if (! $group?->exists && $others->count() >= self::MAX_GROUPS) {
            return __('search_admin.synonyms.errors.limit', ['max' => self::MAX_GROUPS]);
        }

        foreach ($others as $other) {
            $taken = array_intersect($words, $this->normalizeWords($other->words));

            if ($taken !== []) {
                return __('search_admin.synonyms.errors.taken', ['word' => reset($taken)]);
            }
        }

        return null;
    }

    /**
     * Creates the group (`$group` null) or updates it.
     *
     * @param  array{words?: array<mixed>, is_active?: bool}  $data
     *
     * @throws ValidationException
     */
    public function save(?SearchSynonym $group, array $data): SearchSynonym
    {
        // Serialized: the «one group per word» and the group limit checks must not race.
        return Cache::lock('search-synonyms:save', 10)->block(5, function () use ($group, $data): SearchSynonym {
            $words = $data['words'] ?? ($group === null ? [] : $group->words);
            $error = $this->error($words, $group);

            if ($error !== null) {
                throw ValidationException::withMessages(['data.words' => $error]);
            }

            $created = $group === null;
            $group ??= new SearchSynonym;
            $group->fill([
                'words' => $this->normalizeWords($words),
                'is_active' => (bool) ($data['is_active'] ?? $group->is_active ?? true),
            ])->save();

            $this->record($created ? AuditAction::SearchSynonymCreated : AuditAction::SearchSynonymUpdated, $group);

            return $group;
        });
    }

    public function setActive(SearchSynonym $group, bool $active): void
    {
        $group->update(['is_active' => $active]);
        $this->record(AuditAction::SearchSynonymUpdated, $group);
    }

    public function record(AuditAction $action, SearchSynonym $group): void
    {
        $this->audit->record($action, null, $group, ['words' => count($group->words), 'is_active' => $group->is_active]);
    }
}
