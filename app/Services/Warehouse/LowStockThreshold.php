<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Stock\Stockable;
use App\Settings\SalesSettings;
use App\Settings\WarehouseSettings;

/**
 * LS-02: the «low stock» threshold of a unit: its own, for a variant without one the card's, else the shop-wide one.
 * 0 means «do not watch». Thresholds act only while the switch LS-01 is on.
 */
final class LowStockThreshold
{
    public const SOURCE_OWN = 'own';

    public const SOURCE_CARD = 'card';

    public const SOURCE_SHOP = 'shop';

    public function __construct(
        private readonly SalesSettings $sales,
        private readonly WarehouseSettings $warehouse,
    ) {}

    public function enabled(): bool
    {
        return $this->warehouse->low_stock_enabled;
    }

    /** The effective threshold of a unit, whatever the switch says. */
    public function of(Stockable $unit): int
    {
        return $this->resolve($unit)[0];
    }

    /** @return array{int, self::SOURCE_*} the threshold and where it comes from */
    public function resolve(Stockable $unit): array
    {
        if ($unit instanceof ProductVariant) {
            if ($unit->low_stock_threshold !== null) {
                return [$unit->low_stock_threshold, self::SOURCE_OWN];
            }

            $card = $unit->stockProduct()->low_stock_threshold;

            return $card !== null ? [$card, self::SOURCE_CARD] : [$this->sales->low_stock_threshold, self::SOURCE_SHOP];
        }

        $own = $unit instanceof Product ? $unit->low_stock_threshold : null;

        return $own !== null ? [$own, self::SOURCE_OWN] : [$this->sales->low_stock_threshold, self::SOURCE_SHOP];
    }

    /**
     * LS-04: the threshold of the storefront label «мало»: the shop-wide one unless the separate switch is on.
     */
    public function storefront(Stockable $unit): int
    {
        return $this->warehouse->low_stock_enabled && $this->warehouse->low_stock_storefront
            ? $this->of($unit)
            : $this->sales->low_stock_threshold;
    }
}
