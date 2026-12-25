<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountRuleType;
use App\Enums\PromoScope;
use App\Models\DiscountRule;
use App\Services\Catalog\CategoryTree;
use Illuminate\Support\Facades\Cache;

/**
 * DS-13: the active rules with targets and groups (3 queries), cached as plain values under a version that every change
 * of a rule or of the settings bumps. The period, group and channel are checked on every calculation, not here.
 */
final class DiscountRuleRepository
{
    public const VERSION_KEY = 'discounts:version';

    public const TTL = 600;

    public function __construct(private readonly CategoryTree $tree) {}

    /**
     * Rules that are active now or later, ready for {@see DiscountEngine}.
     *
     * @return list<DiscountRuleData>
     */
    public function active(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = Cache::remember('discounts:rules:'.$this->version(), self::TTL, fn (): array => DiscountRule::query()
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()->subSeconds(self::TTL)))
            ->with(['targets', 'groups'])
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->map(fn (DiscountRule $rule): array => DiscountRuleData::fromModel($rule)->toArray())
            ->all());

        $rules = array_map(fn (array $row): DiscountRuleData => $this->expand(DiscountRuleData::fromArray($row)), $rows);

        // BT-01: while «Купите вместе» does not work its rules are calculated nowhere. Filtered after the cache, so the
        // switch acts at once; the setting is read only when there is such a rule.
        $together = array_filter($rules, fn (DiscountRuleData $rule): bool => $rule->type === DiscountRuleType::Together);

        if ($together !== [] && ! app(TogetherFeature::class)->enabled()) {
            $rules = array_values(array_filter($rules, fn (DiscountRuleData $rule): bool => $rule->type !== DiscountRuleType::Together));
        }

        return $rules;
    }

    /** A rule of any state (the editor and the preview), with its categories extended. */
    public function fromModel(DiscountRule $rule): DiscountRuleData
    {
        return $this->expand(DiscountRuleData::fromModel($rule->loadMissing(['targets', 'groups'])));
    }

    public function bump(): void
    {
        Cache::forever(self::VERSION_KEY, uniqid('', true));
    }

    private function version(): string
    {
        $version = Cache::get(self::VERSION_KEY);

        if (! is_string($version) || $version === '') {
            Cache::forever(self::VERSION_KEY, $version = uniqid('', true));
        }

        return $version;
    }

    private function expand(DiscountRuleData $rule): DiscountRuleData
    {
        if ($rule->scope !== PromoScope::Categories || ! $rule->includeSubcategories || $rule->categoryIds === []) {
            return $rule;
        }

        $ids = [];

        foreach ($rule->categoryIds as $id) {
            $ids = [...$ids, ...$this->tree->descendantIds($id)];
        }

        return $rule->withCategoryIds(array_values(array_unique($ids)));
    }
}
