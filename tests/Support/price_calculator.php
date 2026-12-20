<?php

declare(strict_types=1);

use App\Enums\PriceRuleAction;
use App\Services\Pricing\PriceCalculator;
use App\Services\Pricing\PriceInput;
use App\Services\Pricing\PriceResult;
use App\Services\Pricing\PriceRuleData;
use App\Services\Pricing\PricingConfig;
use Carbon\CarbonImmutable;

/**
 * Money in these tests is written in kopecks: 100_000 = 1 000 RUB.
 */
function pcInput(int $base = 100_000, array $overrides = []): PriceInput
{
    return new PriceInput(...array_merge([
        'productId' => 1,
        'categoryId' => 10,
        'brand' => 'Север',
        'isFeatured' => false,
        'isNew' => false,
        'basePrice' => $base,
        'categoryPathIds' => [10, 5, 1],
    ], $overrides));
}

function pcRule(int $id, PriceRuleAction $action, string $value, array $overrides = []): PriceRuleData
{
    return new PriceRuleData(...array_merge([
        'id' => $id,
        'name' => 'Rule '.$id,
        'action' => $action,
        'value' => $value,
    ], $overrides));
}

/**
 * @param  list<PriceRuleData>  $rules
 */
function pcCalc(PriceInput $input, array $rules = [], ?PricingConfig $config = null, ?CarbonImmutable $now = null): PriceResult
{
    return (new PriceCalculator)->calculate($input, $rules, $now ?? CarbonImmutable::parse('2026-06-01 12:00:00'), $config ?? new PricingConfig);
}
