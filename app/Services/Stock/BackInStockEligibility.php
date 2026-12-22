<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\SalesMode;
use App\Services\Sales\ProductActions;
use App\Settings\CatalogSettings;
use App\Settings\SalesSettings;

/**
 * BS-01: whether «Сообщить о поступлении» takes the place of the inactive «Нет в наличии» button. Pure: no queries.
 */
final class BackInStockEligibility
{
    public function __construct(
        private readonly CatalogSettings $catalog,
        private readonly SalesSettings $sales,
    ) {}

    public function enabled(): bool
    {
        return $this->catalog->stock_subscriptions_enabled;
    }

    /**
     * `outOfStock` already means: stock is tracked for the unit, nothing is available and the group's mode sells it.
     * With «под заказ» on there is no button (the shop does not wait for stock then).
     */
    public function shows(ProductActions $actions): bool
    {
        return $this->enabled()
            && ! $this->sales->allow_backorder
            && $actions->outOfStock
            && in_array($actions->mode, [SalesMode::Cart, SalesMode::Reservation, SalesMode::Both], true);
    }
}
