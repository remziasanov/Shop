<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\StorefrontSection;
use App\Services\Access\AccessSet;
use App\Services\Catalog\CatalogFilters;
use App\Support\Money;

/**
 * The fixed set of conditions of a rule collection (CL-04): all given conditions must hold, values inside one condition
 * are OR-ed. A condition is "given" when its key is present; a given list that is empty matches nothing (what is left
 * after the referenced categories, brands or values were deleted). Prices are kopecks.
 */
final readonly class CollectionRules
{
    public const MAX_CATEGORIES = 20;

    public const MAX_BRANDS = 50;

    public const MAX_ATTRIBUTES = 3;

    public const MAX_VALUES = 20;

    public const MAX_DAYS = 365;

    public const FLAGS = [CatalogFilters::FLAG_HIT, CatalogFilters::FLAG_NEW];

    /**
     * @param  list<int>|null  $categories
     * @param  list<string>|null  $brands
     * @param  list<array{attribute_id: int, value_ids: list<int>}>  $attributes
     * @param  list<string>  $flags
     */
    public function __construct(
        public ?array $categories = null,
        public ?array $brands = null,
        public array $attributes = [],
        public ?int $priceFrom = null,
        public ?int $priceTo = null,
        public array $flags = [],
        public bool $discounted = false,
        public bool $inStock = false,
        public ?int $newDays = null,
    ) {}

    /**
     * Reads stored or submitted JSON; unknown keys and invalid values are dropped, limits are applied.
     *
     * @param  array<array-key, mixed>|null  $data
     */
    public static function fromArray(?array $data): self
    {
        $data ??= [];
        $attributes = [];

        foreach (is_array($data['attributes'] ?? null) ? $data['attributes'] : [] as $item) {
            if (count($attributes) >= self::MAX_ATTRIBUTES) {
                break;
            }

            if (is_array($item) && ($id = self::positive($item['attribute_id'] ?? null)) !== null) {
                $attributes[] = ['attribute_id' => $id, 'value_ids' => self::ids($item['value_ids'] ?? [], self::MAX_VALUES)];
            }
        }

        $days = self::positive($data['new_days'] ?? null);

        return new self(
            categories: is_array($data['categories'] ?? null) ? self::ids($data['categories'], self::MAX_CATEGORIES) : null,
            brands: is_array($data['brands'] ?? null) ? self::strings($data['brands'], self::MAX_BRANDS) : null,
            attributes: $attributes,
            priceFrom: self::kopecks($data['price_from'] ?? null),
            priceTo: self::kopecks($data['price_to'] ?? null),
            flags: array_values(array_intersect(self::FLAGS, is_array($data['flags'] ?? null) ? $data['flags'] : [])),
            discounted: ($data['discounted'] ?? false) === true,
            inStock: ($data['in_stock'] ?? false) === true,
            newDays: $days !== null && $days <= self::MAX_DAYS ? $days : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'categories' => $this->categories,
            'brands' => $this->brands,
            'attributes' => $this->attributes === [] ? null : $this->attributes,
            'price_from' => $this->priceFrom,
            'price_to' => $this->priceTo,
            'flags' => $this->flags === [] ? null : $this->flags,
            'discounted' => $this->discounted ?: null,
            'in_stock' => $this->inStock ?: null,
            'new_days' => $this->newDays,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Fields of the admin form (rubles) to rules. An empty field gives no condition.
     *
     * @param  array<array-key, mixed>  $form  keys `rule_*`
     */
    public static function fromForm(array $form): self
    {
        $data = [];

        if (($categories = array_values((array) ($form['rule_categories'] ?? []))) !== []) {
            $data['categories'] = $categories;
        }

        if (($brands = array_values((array) ($form['rule_brands'] ?? []))) !== []) {
            $data['brands'] = $brands;
        }

        $data['attributes'] = array_values(array_filter(
            (array) ($form['rule_attributes'] ?? []),
            fn (mixed $row): bool => is_array($row) && filled($row['attribute_id'] ?? null) && ((array) ($row['value_ids'] ?? [])) !== [],
        ));

        foreach (['price_from' => 'rule_price_from', 'price_to' => 'rule_price_to'] as $key => $field) {
            $value = str_replace([' ', ','], ['', '.'], trim((string) ($form[$field] ?? '')));

            if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $value) === 1) {
                $data[$key] = Money::fromRubles($value);
            }
        }

        $data['flags'] = (array) ($form['rule_flags'] ?? []);
        $data['discounted'] = (bool) ($form['rule_discounted'] ?? false);
        $data['in_stock'] = (bool) ($form['rule_in_stock'] ?? false);
        $data['new_days'] = $form['rule_new_days'] ?? null;

        return self::fromArray($data);
    }

    /**
     * @return array<string, mixed> values of the `rule_*` form fields
     */
    public function toForm(): array
    {
        $rubles = function (?int $kopecks): ?string {
            if ($kopecks === null) {
                return null;
            }

            $text = Money::toRubles($kopecks);

            return str_ends_with($text, '.00') ? substr($text, 0, -3) : $text;
        };

        return [
            'rule_categories' => $this->categories ?? [],
            'rule_brands' => $this->brands ?? [],
            'rule_attributes' => $this->attributes,
            'rule_price_from' => $rubles($this->priceFrom),
            'rule_price_to' => $rubles($this->priceTo),
            'rule_flags' => $this->flags,
            'rule_discounted' => $this->discounted,
            'rule_in_stock' => $this->inStock,
            'rule_new_days' => $this->newDays,
        ];
    }

    /** CL-04: at least one condition besides «only in stock». */
    public function isSufficient(): bool
    {
        return $this->categories !== null || $this->brands !== null || $this->attributes !== []
            || $this->priceFrom !== null || $this->priceTo !== null || $this->flags !== []
            || $this->discounted || $this->newDays !== null;
    }

    public function needsPrices(): bool
    {
        return $this->discounted || $this->priceFrom !== null || $this->priceTo !== null;
    }

    /**
     * Storefront sections the conditions use (CL-06).
     *
     * @return list<StorefrontSection>
     */
    public function sections(): array
    {
        $sections = [];

        if ($this->flags !== []) {
            $sections[] = StorefrontSection::Featured;
        }

        if ($this->discounted) {
            $sections[] = StorefrontSection::Promotions;
        }

        if ($this->brands !== null) {
            $sections[] = StorefrontSection::Brands;
        }

        return $sections;
    }

    /** CL-06: a group lacking a section a condition needs sees no collection, the condition is never dropped. */
    public function allowedFor(AccessSet $access): bool
    {
        foreach ($this->sections() as $section) {
            if (! $access->allowsSection($section)) {
                return false;
            }
        }

        return ! $this->needsPrices() || $access->showsPrices();
    }

    /**
     * Characteristics the rules fix to one value: their filter is hidden (CL-12).
     *
     * @return list<int>
     */
    public function fixedAttributeIds(): array
    {
        return array_values(array_map(
            fn (array $item): int => $item['attribute_id'],
            array_filter($this->attributes, fn (array $item): bool => count($item['value_ids']) === 1),
        ));
    }

    private static function positive(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0 ? (int) $value : null;
    }

    private static function kopecks(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value >= 0 ? (int) $value : null;
    }

    /** @return list<int> */
    private static function ids(mixed $values, int $max): array
    {
        $ids = [];

        foreach (is_array($values) ? $values : [] as $value) {
            if (($id = self::positive($value)) !== null) {
                $ids[$id] = $id;
            }
        }

        return array_slice(array_values($ids), 0, $max);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values, int $max): array
    {
        $strings = [];

        foreach ($values as $value) {
            if (is_string($value) && $value !== '' && mb_strlen($value) <= 255) {
                $strings[] = $value;
            }
        }

        return array_slice(array_values(array_unique($strings)), 0, $max);
    }
}
