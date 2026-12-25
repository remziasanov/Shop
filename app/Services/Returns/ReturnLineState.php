<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Models\OrderItem;
use App\Models\OrderItemComponent;

/**
 * One position of an order as the return form shows it (RT-05): sold, already returned, what a return could still take,
 * what was paid for it (kopecks) and the calculated amounts of the posted returns. A bundle line is shown by its
 * components (BN-42): each is a position of its own, with its share of the net amount of the line.
 */
final readonly class ReturnLineState
{
    public function __construct(
        public OrderItem $item,
        public int $returned,
        public int $net,
        public int $calculated,
        public bool $gone,
        public ?OrderItemComponent $component = null,
    ) {}

    /**
     * The key of the position among the states of an order: the item id, or «c{id}» of a component.
     */
    public static function keyOf(int $itemId, ?int $componentId): int|string
    {
        return $componentId === null ? $itemId : 'c'.$componentId;
    }

    public function key(): int|string
    {
        return self::keyOf($this->item->id, $this->component?->id);
    }

    public function sold(): int
    {
        return $this->component === null ? $this->item->qty : $this->component->qty;
    }

    public function available(): int
    {
        return max(0, $this->sold() - $this->returned);
    }

    public function sku(): string
    {
        return $this->component === null ? $this->item->sku : $this->component->sku;
    }

    /** «Набор для кофе → Кофе 250 г» for a component (BN-45). */
    public function name(): string
    {
        return $this->component === null
            ? $this->item->displayName()
            : __('returns.bundle_part', ['bundle' => $this->item->displayName(), 'name' => $this->component->displayName()]);
    }

    public function costPrice(): ?string
    {
        return $this->component === null ? $this->item->cost_price : $this->component->cost_price;
    }
}
