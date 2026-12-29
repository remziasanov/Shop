<?php

declare(strict_types=1);

use App\Enums\ContractPriceMode;
use App\Models\Customer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Settings\B2bSettings;

/** Switches contract prices on (CP-01) with the mode of CP-03. */
function contractsOn(ContractPriceMode $mode = ContractPriceMode::Fixed, int $noticeDays = 14): B2bSettings
{
    $settings = app(B2bSettings::class);
    $settings->contract_prices_enabled = true;
    $settings->contract_price_mode = $mode;
    $settings->contract_expiry_notice_days = $noticeDays;
    $settings->save();

    return $settings;
}

/**
 * A price list with rows «unit, min_qty, price» and, optionally, the customer it is assigned to.
 *
 * @param  list<array{0: Product|ProductVariant, 1: int, 2: string}>  $rows
 * @param  array<string, mixed>  $attributes
 */
function contractList(array $rows = [], ?Customer $customer = null, array $attributes = []): PriceList
{
    $list = PriceList::factory()->create($attributes);

    foreach ($rows as [$unit, $minQty, $price]) {
        PriceListItem::factory()->create([
            'price_list_id' => $list->id,
            'product_id' => $unit instanceof ProductVariant ? $unit->product_id : $unit->id,
            'variant_id' => $unit instanceof ProductVariant ? $unit->id : null,
            'min_qty' => $minQty,
            'price' => $price,
        ]);
    }

    $customer?->forceFill(['price_list_id' => $list->id])->save();

    return $list;
}
