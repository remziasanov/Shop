<?php

declare(strict_types=1);

use App\Enums\DiscountRuleType;
use App\Enums\DiscountTargetRole;
use App\Enums\PromoScope;
use App\Enums\PromoTargetType;
use App\Models\DiscountRule;
use App\Models\Product;
use App\Services\Discounts\DiscountRuleRepository;
use App\Settings\CatalogSettings;

function togetherOn(bool $enabled = true): void
{
    $settings = app(CatalogSettings::class);
    $settings->together_enabled = $enabled;
    $settings->save();
}

/**
 * «Чехол к телефону»: the companions of the main product at a discount.
 *
 * @param  list<Product>  $companions
 * @param  array<string, mixed>  $attributes
 */
function togetherRule(Product $main, array $companions, array $attributes = []): DiscountRule
{
    $rule = discountRule(['type' => DiscountRuleType::Together, 'value' => '20.00', 'scope' => PromoScope::Products, 'public_name' => 'Чехол к телефону', ...$attributes], [$main->id]);

    foreach ($companions as $companion) {
        $rule->targets()->create(['target_type' => PromoTargetType::Product, 'target_id' => $companion->id, 'role' => DiscountTargetRole::Companion]);
    }

    app(DiscountRuleRepository::class)->bump();

    return $rule->refresh();
}

/**
 * Scenario 48: a smartphone, a case and a glass, with both switches on and the rule.
 *
 * @return array{phone: Product, case: Product, glass: Product, rule: DiscountRule}
 */
function phoneSet(): array
{
    discountsOn();
    togetherOn();
    $phone = sellable(['name' => 'Смартфон', 'sku' => 'PHONE', 'base_price' => '24990.00', 'stock_qty' => 10]);
    $case = sellable(['name' => 'Чехол', 'sku' => 'CASE', 'base_price' => '1200.00', 'stock_qty' => 10]);
    $glass = sellable(['name' => 'Стекло', 'sku' => 'GLASS', 'base_price' => '600.00', 'stock_qty' => 10]);
    $rule = togetherRule($phone, [$case, $glass]);

    return ['phone' => $phone, 'case' => $case, 'glass' => $glass, 'rule' => $rule];
}
