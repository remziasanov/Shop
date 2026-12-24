<?php

declare(strict_types=1);

use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\PromoScope;
use App\Enums\PromoTargetType;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Product;
use App\Models\PromoCode;
use App\Settings\DiscountSettings;

function discountsOn(DiscountFloor $floor = DiscountFloor::None, bool $enabled = true): void
{
    $settings = app(DiscountSettings::class);
    $settings->enabled = $enabled;
    $settings->floor = $floor;
    $settings->save();
}

/**
 * An active rule for guests and retail, with targets of its scope.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<int|string>  $targets  category / product ids or brand names
 */
function discountRule(array $attributes = [], array $targets = [], ?array $groups = null): DiscountRule
{
    $rule = DiscountRule::factory()->active()->create($attributes);
    $rule->groups()->sync($groups ?? [CustomerGroup::guest()->id, CustomerGroup::retail()->id]);
    $type = $rule->scope->targetType();

    foreach ($targets as $target) {
        $rule->targets()->create([
            'target_type' => $type,
            'target_id' => $type === PromoTargetType::Brand ? null : (int) $target,
            'target_value' => $type === PromoTargetType::Brand ? (string) $target : null,
        ]);
    }

    return $rule->refresh();
}

/**
 * The demo catalog of scenario 38: socks 250 ₽ (their own category), a shirt 1 990 ₽, three rules and two codes.
 *
 * @return array{socks: Product, shirt: Product, nth: DiscountRule, percent: DiscountRule, fixed: DiscountRule}
 */
function scenario38(): array
{
    discountsOn();
    $category = Category::factory()->create(['name' => 'Носки']);
    $socks = sellable(['base_price' => '250.00', 'stock_qty' => 100]);
    $socks->forceFill(['category_id' => $category->id])->save();
    $shirt = sellable(['base_price' => '1990.00', 'stock_qty' => 100]);

    $nth = discountRule(['name' => '2+1 на носки', 'public_name' => '2+1 на носки', 'type' => DiscountRuleType::NthItem, 'value' => '100.00', 'buy_qty' => 2, 'scope' => PromoScope::Categories, 'priority' => 10], [$category->id]);
    $percent = discountRule(['public_name' => '−10 % от 5 000 ₽', 'value' => '10.00', 'min_subtotal' => '5000.00', 'priority' => 20]);
    $fixed = discountRule(['public_name' => '−300 ₽ от 3 000 ₽', 'type' => DiscountRuleType::Fixed, 'value' => '300.00', 'min_subtotal' => '3000.00', 'priority' => 30, 'combines_with_promo' => true]);
    PromoCode::factory()->create(['code' => 'SPRING10', 'value' => '10']);
    PromoCode::factory()->create(['code' => 'MINI5', 'value' => '5']);

    return ['socks' => $socks->refresh(), 'shirt' => $shirt, 'nth' => $nth, 'percent' => $percent, 'fixed' => $fixed];
}
