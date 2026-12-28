<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\BundlePriceMode;
use App\Enums\DiscountRuleType;
use App\Enums\DiscountTargetRole;
use App\Enums\ProductKind;
use App\Enums\PromoScope;
use App\Enums\PromoTargetType;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Product;
use App\Services\Bundles\BundleAggregator;
use App\Services\Bundles\BundleEditor;
use App\Services\Discounts\DiscountRuleRepository;
use App\Settings\CatalogSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Demo data of version 3.5 (NF-146): a set of three demo products with −10 %, a pack of one product ×6 with its own
 * price and an inactive «Купите вместе» rule; of 3.6.1, a set with a product whose variant the buyer chooses. The
 * switches are not saved: bundles (and the choice) are on in memory for the write only (D-234), so the set with a choice
 * is not sold until the choice is switched on. Idempotent by the article and the rule name; the demo bundle order is one of {@see DemoOrderSeeder}.
 */
final class DemoBundleSeeder
{
    public const SET_SKU = 'DEMO-SET-1';

    public const PACK_SKU = 'DEMO-PACK-6';

    public const CHOICE_SKU = 'DEMO-CHOICE-1';

    public const RULE_NAME = DemoDiscountSeeder::NAME_PREFIX.'купите вместе';

    public function __construct(
        private readonly BundleEditor $editor,
        private readonly CatalogSettings $settings,
        private readonly DiscountRuleRepository $rules,
        private readonly BundleAggregator $aggregator,
    ) {}

    public function run(): void
    {
        $parts = $this->components();

        if (count($parts) < 3) {
            return;
        }

        $enabled = $this->settings->bundles_enabled;
        $choice = $this->settings->bundle_choice_enabled;

        try {
            $this->bundle(self::SET_SKU, 'Набор для дома', $parts[0], [[$parts[0], 1], [$parts[1], 1], [$parts[2], 1]], BundlePriceMode::Percent, '10');
            $price = Money::toRubles(intdiv(Money::fromRubles((string) $parts[1]->final_price) * 6 * 85, 100));
            $this->bundle(self::PACK_SKU, 'Упаковка из 6 шт: '.$parts[1]->name, $parts[1], [[$parts[1], 6]], BundlePriceMode::Fixed, null, $price);
            $this->choiceBundle($parts[0]);
        } finally {
            $this->settings->bundles_enabled = $enabled;
            $this->settings->bundle_choice_enabled = $choice;
        }

        $this->rule($parts[0], $parts[2]);
        // The figures written with the switch on in memory are recomputed with the stored one.
        $this->aggregator->refresh(array_values(Product::query()->where('sku', self::CHOICE_SKU)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()));
    }

    /** A demo product and any variant of a demo card with variants, «−10 %». */
    private function choiceBundle(Product $like): void
    {
        $card = Product::query()
            ->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')
            ->where('has_variants', true)->where('is_active', true)->where('price_on_request', false)->whereNull('age_restriction')
            ->whereHas('variants', fn ($query) => $query->where('is_active', true))
            ->orderBy('sku')->first();

        if ($card !== null && $card->variants()->where('is_active', true)->count() <= 30) {
            $this->bundle(self::CHOICE_SKU, 'Набор с выбором модификации', $like, [[$like, 1], [$card, 1]], BundlePriceMode::Percent, '10');
        }
    }

    /** Before the demo products: their composition rows forbid removing the components. */
    public function fresh(): void
    {
        Product::withTrashed()->whereIn('sku', [self::SET_SKU, self::PACK_SKU, self::CHOICE_SKU])->where('kind', ProductKind::Bundle->value)
            ->each(fn (Product $bundle) => $bundle->forceDelete());
    }

    /**
     * Three demo products that are always for sale and not on a promotion.
     *
     * @return list<Product>
     */
    private function components(): array
    {
        return array_values(Product::query()
            ->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')
            ->whereNotIn('sku', [self::SET_SKU, self::PACK_SKU, self::CHOICE_SKU])
            ->where('kind', ProductKind::Simple->value)
            ->where('is_active', true)->where('has_variants', false)->where('price_on_request', false)
            ->whereNull('age_restriction')->whereNull('compare_at_price')
            ->whereNotNull('stock_qty')->where('stock_qty', '>=', 12)
            ->orderBy('sku')->limit(3)->get()->all());
    }

    /**
     * @param  list<array{Product, int}>  $parts
     */
    private function bundle(string $sku, string $name, Product $like, array $parts, BundlePriceMode $mode, ?string $discount, ?string $price = null): void
    {
        if (Product::withTrashed()->where('sku', $sku)->exists()) {
            return;
        }

        // BundleEditor checks the switches; a mark write refreshes the settings from storage, so they are set each time.
        $this->settings->bundles_enabled = true;
        $this->settings->bundle_choice_enabled = true;

        DB::transaction(function () use ($sku, $name, $like, $parts, $mode, $discount, $price): void {
            $bundle = new Product([
                'sku' => $sku, 'name' => $name, 'slug' => strtolower($sku), 'category_id' => $like->category_id,
                'base_price' => $price ?? '1.00', 'unit' => 'шт', 'is_active' => true,
                'short_description' => 'Демонстрационный комплект.',
            ]);
            $bundle->kind = ProductKind::Bundle;
            $bundle->save();

            $this->editor->save($bundle, array_map(fn (array $part): array => ['unit' => ($part[0]->has_variants ? 'c:' : 'p:').$part[0]->id, 'qty' => $part[1]], $parts), $mode, $discount);
        });
    }

    /** An inactive rule; the switch of «Купите вместе» is not touched. */
    private function rule(Product $main, Product $companion): void
    {
        if (DiscountRule::query()->where('name', self::RULE_NAME)->exists()) {
            return;
        }

        DB::transaction(function () use ($main, $companion): void {
            $rule = DiscountRule::query()->create([
                'name' => self::RULE_NAME, 'public_name' => 'Вместе дешевле', 'is_active' => false,
                'type' => DiscountRuleType::Together, 'value' => '20.00', 'scope' => PromoScope::Products, 'priority' => 50,
            ]);
            $rule->groups()->sync([CustomerGroup::guest()->id, CustomerGroup::retail()->id]);
            $rule->targets()->create(['target_type' => PromoTargetType::Product, 'target_id' => $main->id]);
            $rule->targets()->create(['target_type' => PromoTargetType::Product, 'target_id' => $companion->id, 'role' => DiscountTargetRole::Companion]);
        });

        $this->rules->bump();
    }
}
