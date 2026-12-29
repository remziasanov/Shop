<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\OrderItem;
use App\Services\Discounts\DiscountResult;
use App\Services\Discounts\DiscountRuleData;
use App\Services\Promo\PromoResult;
use App\Services\Stock\StockChange;
use App\Services\Stock\StockEffect;

/**
 * What saving an editor form would do (OE-10): the positions after the edit, the removed ones, the field values, the
 * totals before and after (kopecks), the stock effect of every position, the log rows and the warnings. Built by
 * {@see OrderEditor}; the preview shows it, the save writes it.
 */
final class EditPlan
{
    /** @var list<PlannedLine> */
    public array $lines = [];

    /** @var list<OrderItem> */
    public array $removed = [];

    /** @var array<int, PlannedBundle> BN-40: the compositions of the removed bundle lines, by order item id */
    public array $removedBundles = [];

    /** @var list<StockChange> */
    public array $stockChanges = [];

    /** @var list<StockEffect> */
    public array $effects = [];

    /** @var array<string, string|bool|null> order column => new value (only columns that differ from the stored ones) */
    public array $orderFields = [];

    /** @var list<PlannedChange> */
    public array $changes = [];

    /** @var list<string> */
    public array $warnings = [];

    public int $oldItemsTotal = 0;

    public int $newItemsTotal = 0;

    public int $oldTotal = 0;

    public int $newTotal = 0;

    public int $oldAutoDiscount = 0;

    public int $autoDiscount = 0;

    /** DS-19: the «Автоматические скидки» checkbox was changed. */
    /** CR-08: the order gets deferred payment (true) or leaves it (false); null = unchanged. */
    public ?bool $creditSwitch = null;

    public bool $autoToggled = false;

    /** The rules of a new (manual) order, to be written as its snapshot. */
    public ?DiscountResult $discounts = null;

    /**
     * @var array<int, array{amount: int, rule: DiscountRuleData|null, units?: int|null}> existing `order_discounts` row id => amount after
     *                                                                                    the edit; `rule` when the snapshot is refreshed
     */
    public array $discountRows = [];

    /** DS-12: the typed code of a manual order lost to the automatic discounts and is not counted. */
    public bool $promoLost = false;

    public int $oldPromoDiscount = 0;

    public int $promoDiscount = 0;

    public int $deliveryPrice = 0;

    /** DL-13: the delivery data to write; null = leave the stored row as it is. */
    public ?DeliveryPlan $delivery = null;

    /** DL-13: the staff member confirmed the unconfirmed delivery price. */
    public bool $deliveryConfirmed = false;

    /** DL-13: the method no longer has delivery data: delete the row. */
    public bool $deliveryForgotten = false;

    public int $manualDiscount = 0;

    /** LP-17: the points of the order before and after the save (whole points). */
    public int $oldPoints = 0;

    public int $points = 0;

    /** GC-20: what saving gives back to the certificate / takes from it (kopecks). */
    public int $certificateRestore = 0;

    public int $certificateRedeem = 0;

    /** The order has a promo code whose row is gone: its stored discount is kept as it is (capped by the items total). */
    public bool $promoKept = false;

    public ?PromoResult $promo = null;

    /**
     * Whether saving would change anything. Stock rows only accompany item rows and the derived amounts (items total,
     * total, promo discount) only follow other changes, so neither counts on its own.
     */
    public function hasChanges(): bool
    {
        if ($this->autoToggled || $this->certificateRedeem > 0) {
            return true;
        }

        foreach ($this->changes as $change) {
            if (! in_array($change->field, ['items_total', 'total', 'promo_discount', 'auto_discount'], true)) {
                return true;
            }
        }

        return false;
    }

    public function totalDelta(): int
    {
        return $this->newTotal - $this->oldTotal;
    }

    public function effectFor(int|string $key): ?StockEffect
    {
        foreach ($this->effects as $effect) {
            if ($effect->key === $key) {
                return $effect;
            }
        }

        return null;
    }
}
