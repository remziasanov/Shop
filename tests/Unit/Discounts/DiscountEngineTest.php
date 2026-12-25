<?php

declare(strict_types=1);

use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Enums\PromoScope;
use App\Services\Discounts\DiscountContext;
use App\Services\Discounts\DiscountEngine;
use App\Services\Discounts\DiscountLine;
use App\Services\Discounts\DiscountResult;
use App\Services\Discounts\DiscountRuleData;
use App\Services\Discounts\DiscountTexts;
use App\Support\DiscountMath;
use Carbon\CarbonImmutable;

/**
 * DS-08…DS-11, DS-26: the pure engine without a database. Money is kopecks.
 */

/** @param  array<string, mixed>  $values */
function urule(int $id, array $values = []): DiscountRuleData
{
    return new DiscountRuleData(...array_merge([
        'id' => $id, 'publicName' => 'R'.$id, 'type' => DiscountRuleType::Percent, 'value' => 1000, 'rawValue' => '10.00',
        'buyQty' => null, 'maxRepeats' => null, 'scope' => PromoScope::All, 'includeSubcategories' => true, 'categoryIds' => [],
        'productIds' => [], 'brands' => [], 'minSubtotal' => null, 'minQty' => null, 'groupIds' => [1], 'channels' => [],
        'startsAt' => null, 'endsAt' => null, 'priority' => 100, 'stackable' => false, 'combinesWithPromo' => false,
        'appliesToDiscounted' => false, 'maxDiscount' => null, 'showHint' => true,
    ], $values));
}

function uline(int $product, int $price, int $qty = 1, bool $discounted = false, bool $manual = false, ?int $cost = null, ?int $category = null, ?string $brand = null): DiscountLine
{
    return new DiscountLine($product, $product, null, $category, $brand, $qty, $price, $discounted, $manual, $cost);
}

function uctx(array $values = []): DiscountContext
{
    return new DiscountContext(...array_merge(['groupId' => 1, 'channel' => OrderChannel::Web, 'at' => CarbonImmutable::parse('2026-12-24 12:00:00')], $values));
}

/**
 * @param  list<DiscountLine>  $lines
 * @param  list<DiscountRuleData>  $rules
 */
function uevaluate(array $lines, array $rules, ?DiscountContext $context = null): DiscountResult
{
    return (new DiscountEngine)->evaluate($lines, $rules, $context ?? uctx());
}

it('rounds a percent half-up to the kopeck per line (DS-10)', function (): void {
    // 10.50 % of 0.05 ₽ = 0.525 kopecks of a kopeck: 5 * 1050 / 10000 = 0.525 → 1.
    expect(DiscountMath::percentOf(5, 1050))->toBe(1)
        ->and(DiscountMath::percentOf(4, 1050))->toBe(0)
        ->and(uevaluate([uline(1, 1005), uline(2, 1005)], [urule(1, ['value' => 1000])])->lines)->toBe([1 => 101, 2 => 101]);
});

it('splits a fixed amount by largest remainder, the extra kopeck to the earlier key (DS-10)', function (): void {
    $result = uevaluate([uline(2, 100), uline(1, 100), uline(3, 100)], [urule(1, ['type' => DiscountRuleType::Fixed, 'value' => 100])]);

    expect($result->lines)->toBe([1 => 34, 2 => 33, 3 => 33])->and($result->total())->toBe(100);
});

it('never takes more than the line or the sum of the bases (DS-10)', function (): void {
    $result = uevaluate([uline(1, 100)], [urule(1, ['type' => DiscountRuleType::Fixed, 'value' => 5000])]);

    expect($result->total())->toBe(100);
});

it('discounts the cheapest units of «every N+1-th», across rows (DS-03, DS-10)', function (): void {
    $rule = urule(1, ['type' => DiscountRuleType::NthItem, 'value' => 10000, 'buyQty' => 2]);

    // 4 × 250 + 2 × 100 = 6 units, k = 2: the two cheapest units.
    expect(uevaluate([uline(1, 25000, 4), uline(2, 10000, 2)], [$rule])->lines)->toBe([2 => 20000])
        // N = 1, X = 50 with a repeat limit of one.
        ->and(uevaluate([uline(1, 999, 6)], [urule(2, ['type' => DiscountRuleType::NthItem, 'value' => 5000, 'buyQty' => 1, 'maxRepeats' => 1])])->lines)->toBe([1 => 500])
        // Fewer than N + 1 units: nothing.
        ->and(uevaluate([uline(1, 25000, 2)], [$rule])->total())->toBe(0);
});

it('limits a rule and splits the limit in proportion (DS-02, DS-10)', function (): void {
    $result = uevaluate([uline(1, 10000), uline(2, 30000)], [urule(1, ['value' => 1000, 'maxDiscount' => 1000])]);

    expect($result->lines)->toBe([1 => 250, 2 => 750]);
});

it('gives a line to the first non-stackable rule by priority and adds stackable ones one after another (DS-09)', function (): void {
    $plain = [urule(1, ['value' => 1000, 'priority' => 10]), urule(2, ['value' => 500, 'priority' => 20])];
    $stacked = [urule(1, ['value' => 1000, 'priority' => 10, 'stackable' => true]), urule(2, ['value' => 500, 'priority' => 20, 'stackable' => true])];
    $mixed = [urule(1, ['value' => 1000, 'priority' => 10]), urule(2, ['value' => 500, 'priority' => 20, 'stackable' => true])];

    expect(uevaluate([uline(1, 10000)], $plain)->total())->toBe(1000)
        // −10 % then −5 % of the remainder: 14.5 %, not 15 %.
        ->and(uevaluate([uline(1, 10000)], $stacked)->total())->toBe(1450)
        ->and(uevaluate([uline(1, 10000)], $mixed)->total())->toBe(1000)
        ->and(uevaluate([uline(1, 10000)], $plain)->skipped[0]->reason)->toBe('occupied');
});

it('orders equal priorities by id and does not depend on the order of the rows (DS-09)', function (): void {
    $rules = [urule(7, ['value' => 2000]), urule(3, ['value' => 1000])];
    $a = uevaluate([uline(1, 10000), uline(2, 333)], $rules);
    $b = uevaluate([uline(2, 333), uline(1, 10000)], array_reverse($rules));

    expect($a->rules[0]->rule->id)->toBe(3)->and($a->lines)->toBe($b->lines);
});

it('checks the subtotal on the whole cart and the quantity on the rows left to the rule (DS-05, DS-09)', function (): void {
    $first = urule(1, ['scope' => PromoScope::Products, 'productIds' => [1], 'priority' => 1]);
    $second = urule(2, ['minQty' => 2, 'priority' => 2]);
    $third = urule(3, ['minSubtotal' => 30000, 'priority' => 3]);

    $result = uevaluate([uline(1, 10000, 2), uline(2, 10000)], [$first, $second, $third]);

    // Rule 2 has one unit left (row 1 is taken); rule 3 counts the whole cart (300 ₽) and takes row 2.
    expect(collect($result->skipped)->pluck('reason', 'rule.id')->all())->toBe([2 => 'qty'])
        ->and($result->rules[1]->rule->id)->toBe(3)
        ->and($result->lines)->toBe([1 => 2000, 2 => 1000]);
});

it('leaves out promotion rows without the flag, manual prices and rows outside the scope (DS-07, DS-04)', function (): void {
    $lines = [uline(1, 10000, discounted: true), uline(2, 10000, manual: true), uline(3, 10000, brand: ' ACME '), uline(4, 10000, category: 5)];

    expect(uevaluate($lines, [urule(1)])->lines)->toBe([3 => 1000, 4 => 1000])
        ->and(uevaluate($lines, [urule(1, ['appliesToDiscounted' => true])])->lines)->toBe([1 => 1000, 3 => 1000, 4 => 1000])
        ->and(uevaluate($lines, [urule(1, ['scope' => PromoScope::Brands, 'brands' => ['acme']])])->lines)->toBe([3 => 1000])
        ->and(uevaluate($lines, [urule(1, ['scope' => PromoScope::Categories, 'categoryIds' => [5]])])->lines)->toBe([4 => 1000])
        ->and(uevaluate($lines, [urule(1, ['scope' => PromoScope::Products, 'productIds' => []])])->skipped[0]->reason)->toBe('no_targets');
});

it('checks period, group and channel unless the rules were already promised (DS-02, DS-06, DS-19)', function (): void {
    $at = CarbonImmutable::parse('2026-12-24 12:00:00')->getTimestamp();
    $lines = [uline(1, 10000)];
    $rules = [
        urule(1, ['startsAt' => $at + 1]),
        urule(2, ['groupIds' => [2], 'priority' => 101]),
        urule(3, ['channels' => ['telegram'], 'priority' => 102]),
    ];

    expect(collect(uevaluate($lines, $rules)->skipped)->pluck('reason')->all())->toBe(['period', 'group', 'channel'])
        // Start inclusive, end inclusive to the second.
        ->and(uevaluate($lines, [urule(4, ['startsAt' => $at, 'endsAt' => $at])])->total())->toBe(1000)
        ->and(uevaluate($lines, $rules, uctx(['channel' => OrderChannel::Telegram]))->rules[0]->rule->id)->toBe(3)
        ->and(uevaluate($lines, $rules, uctx(['ignoreGates' => true]))->rules[0]->rule->id)->toBe(1);
});

it('does not push a line below the purchase price with the floor on, and does not carry the cut over (DS-11)', function (): void {
    $rule = urule(1, ['type' => DiscountRuleType::NthItem, 'value' => 10000, 'buyQty' => 2]);
    $lines = [uline(1, 25000, 3, cost: 20000), uline(2, 10000)];

    $none = uevaluate($lines, [$rule]);
    $floor = uevaluate($lines, [$rule], uctx(['floor' => DiscountFloor::Cost]));

    expect($none->total())->toBe(10000)
        ->and(uevaluate([uline(1, 25000, 3, cost: 20000)], [$rule])->total())->toBe(25000)
        ->and(uevaluate([uline(1, 25000, 3, cost: 20000)], [$rule], uctx(['floor' => DiscountFloor::Cost]))->total())->toBe(15000)
        ->and($floor->clipped)->toBe([])
        // No purchase price: the floor is zero.
        ->and(uevaluate([uline(1, 100)], [urule(2, ['value' => 10000])], uctx(['floor' => DiscountFloor::Cost]))->total())->toBe(100);
});

it('suggests the closest next step and only when it would add something (DS-14)', function (): void {
    $engine = new DiscountEngine;
    $hint = function (array $lines, array $rules) use ($engine) {
        return $engine->hint($lines, $rules, uctx(), $engine->evaluate($lines, $rules, uctx()));
    };
    $sum = urule(1, ['minSubtotal' => 500000]);
    $nth = urule(2, ['type' => DiscountRuleType::NthItem, 'value' => 10000, 'buyQty' => 2, 'priority' => 50]);

    expect($hint([uline(1, 452000)], [$sum])?->missingSum)->toBe(48000)
        ->and($hint([uline(1, 25000, 2)], [$nth])?->missingQty)->toBe(1)
        ->and($hint([uline(1, 25000, 2)], [$sum, $nth])?->rule->id)->toBe(2)
        // A rule that would lose to the one working on the rows is not offered.
        ->and($hint([uline(1, 452000)], [urule(3, ['value' => 3000, 'priority' => 1]), $sum]))->toBeNull()
        ->and($hint([], [$sum]))->toBeNull();
});

it('writes the short and the product page texts (DS-16)', function (): void {
    expect(DiscountTexts::nth(urule(1, ['type' => DiscountRuleType::NthItem, 'value' => 10000, 'buyQty' => 2])))->toBe('2+1')
        ->and(DiscountTexts::percent(1050))->toBe('10,5')
        ->and(DiscountTexts::productLine(urule(1, ['minSubtotal' => 500000])))->toContain('−10 %', 'при заказе от')
        ->and(DiscountTexts::productLine(urule(1, ['value' => 700, 'minQty' => 3])))->toBe('От 3 шт — скидка 7 %')
        ->and(DiscountTexts::productLine(urule(1, ['type' => DiscountRuleType::NthItem, 'value' => 10000, 'buyQty' => 2])))->toBe('2+1: каждый третий товар бесплатно');
});

it('takes every row «2+1» counted, the paid ones too, from a rule that does not combine (DS-09)', function (): void {
    $nth = ['type' => DiscountRuleType::NthItem, 'value' => 10000, 'buyQty' => 2, 'priority' => 1];
    $lines = [uline(1, 25000, 2), uline(2, 10000)];
    $result = uevaluate($lines, [urule(1, $nth), urule(2, ['priority' => 2])]);

    // Row 1 holds only «bought» units: it gets no percent either.
    expect($result->lines)->toBe([2 => 10000])
        ->and($result->skipped[0]->reason)->toBe('occupied')
        // Two combining rules: the percent works on the remainders.
        ->and(uevaluate($lines, [urule(1, [...$nth, 'stackable' => true]), urule(2, ['priority' => 2, 'stackable' => true])])->lines)->toBe([1 => 5000, 2 => 10000])
        // A rule that did not fire takes no rows.
        ->and(uevaluate([uline(1, 25000, 2)], [urule(1, $nth), urule(2, ['priority' => 2])])->lines)->toBe([1 => 5000]);
});

/** @param  array<string, mixed>  $values */
function utogether(int $id, array $values = []): DiscountRuleData
{
    return urule($id, ['type' => DiscountRuleType::Together, 'value' => 2000, 'rawValue' => '20.00', 'scope' => PromoScope::Products,
        'productIds' => [1], 'companionIds' => [2, 3], ...$values]);
}

it('gives the discount to one companion unit per main unit (BT-03)', function (): void {
    $one = uevaluate([uline(1, 2499000), uline(2, 120000)], [utogether(1)]);

    expect($one->lines)->toBe([2 => 24000])->and($one->rules[0]->units)->toBe(1);
});

it('discounts the dearest companion units and respects «не больше пар» (BT-03)', function (): void {
    $lines = [uline(1, 1000000, 2), uline(2, 120000, 2), uline(3, 60000)];
    $two = uevaluate($lines, [utogether(1)]);
    $capped = uevaluate($lines, [utogether(1, ['maxRepeats' => 1])]);

    expect($two->lines)->toBe([2 => 48000])->and($two->rules[0]->units)->toBe(2)
        ->and($capped->lines)->toBe([2 => 24000]);
});

it('counts a row that is both main and companion as main (BT-03)', function (): void {
    $rule = utogether(1, ['productIds' => [1, 2], 'companionIds' => [2, 3]]);

    expect(uevaluate([uline(2, 1000, 5)], [$rule])->lines)->toBe([])
        ->and(uevaluate([uline(2, 1000, 5), uline(3, 500)], [$rule])->lines)->toBe([3 => 100]);
});

it('gives a gift at 100 % and rounds half a kopeck up (BT-03)', function (): void {
    expect(uevaluate([uline(1, 1000), uline(2, 999)], [utogether(1, ['value' => 10000])])->lines)->toBe([2 => 999])
        ->and(uevaluate([uline(1, 1000), uline(2, 1005)], [utogether(1, ['value' => 1000])])->lines)->toBe([2 => 101]);
});

it('takes only the rows of the pairs, so other rules use the rest (DS-09, BT-03)', function (): void {
    // Main 2 units, one companion: the second main row stays free for the next rule.
    $percent = urule(2, ['priority' => 200]);
    $result = uevaluate([uline(1, 100000, 1), uline(4, 100000), uline(2, 10000)], [utogether(1, ['productIds' => [1, 4]]), $percent]);

    expect($result->lines)->toBe([2 => 2000, 4 => 10000]);
    // Rows of one rule are not combined with a «2+1» that already holds them.
    $nth = urule(3, ['type' => DiscountRuleType::NthItem, 'value' => 10000, 'buyQty' => 2, 'priority' => 1]);
    $held = uevaluate([uline(1, 1000), uline(2, 900, 3)], [$nth, utogether(1)]);

    expect($held->lines)->toBe([2 => 900])->and($held->skipped[0]->reason)->toBe('occupied');
});

it('keeps the price floor, the rule limit and the promotion flag (DS-11, BT-03)', function (): void {
    $floor = uctx(['floor' => DiscountFloor::Cost]);

    expect(uevaluate([uline(1, 1000), uline(2, 1000, cost: 950)], [utogether(1)], $floor)->lines)->toBe([2 => 50])
        ->and(uevaluate([uline(1, 1000), uline(2, 1000)], [utogether(1, ['maxDiscount' => 70])])->lines)->toBe([2 => 70])
        ->and(uevaluate([uline(1, 1000), uline(2, 1000, discounted: true)], [utogether(1)])->lines)->toBe([])
        ->and(uevaluate([uline(1, 1000, discounted: true), uline(2, 1000)], [utogether(1, ['appliesToDiscounted' => true])])->lines)->toBe([2 => 200]);
});

it('does not fire without a pair or without targets (BT-02)', function (): void {
    expect(uevaluate([uline(1, 1000)], [utogether(1)])->skipped[0]->reason)->toBe('no_pair')
        ->and(uevaluate([uline(1, 1000), uline(2, 100)], [utogether(1, ['companionIds' => []])])->skipped[0]->reason)->toBe('no_targets');
});
