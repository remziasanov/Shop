<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\CollectionMode;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Collection;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CategoryTree;

/**
 * Warnings of the admin form (CL-04, CL-20, CL-24); none of them blocks saving.
 */
final class CollectionWarnings
{
    public function __construct(
        private readonly CategoryTree $tree,
        private readonly CatalogAccess $access,
        private readonly CollectionCounts $counts,
        private readonly CollectionDuplicates $duplicates,
        private readonly CollectionSaver $saver,
    ) {}

    /** @return list<string> */
    public function for(Collection $collection): array
    {
        $warnings = [];
        $guest = $this->access->guest();

        if ($collection->mode === CollectionMode::Rules) {
            $rules = CollectionRules::fromArray($collection->rules);

            // What the check against the catalog would drop today is what was deleted since the last save.
            if ($this->saver->checked($rules)->toArray() !== $rules->toArray()) {
                $warnings[] = __('collections.warnings.missing');
            }

            $category = $this->duplicates->categoryOnly($rules);

            if ($category !== null && ($node = $this->tree->node($category)) !== null) {
                $warnings[] = __('collections.warnings.category_duplicate', ['name' => $node->name]);
            }

            if (($page = $this->duplicates->filterPage($rules)) !== null) {
                $attribute = Attribute::query()->find($page['attribute_id']);
                $value = AttributeValue::query()->find($page['value_id']);
                $node = $this->tree->node($page['category_id']);

                if ($attribute?->index_single_value && $value !== null && $node !== null) {
                    $warnings[] = __('collections.warnings.filter_page', ['name' => $node->name.' — '.$value->value]);
                }
            }

            if (! $rules->allowedFor($guest)) {
                $warnings[] = __('collections.warnings.guest_section');
            }

            $signature = $this->duplicates->signature($rules);
            $twins = Collection::query()->where('is_active', true)->where('mode', CollectionMode::Rules->value)
                ->whereKeyNot($collection->id)->get(['id', 'name', 'rules'])
                ->filter(fn (Collection $other): bool => $this->duplicates->signature(CollectionRules::fromArray($other->rules)) === $signature);

            if ($collection->is_active && $twins->isNotEmpty()) {
                $warnings[] = __('collections.warnings.same_rules', ['names' => $twins->pluck('name')->implode(', ')]);
            }
        }

        if (($this->counts->for([$collection], $guest)[$collection->id] ?? 0) === 0) {
            $warnings[] = __('collections.warnings.empty');
        }

        return $warnings;
    }
}
