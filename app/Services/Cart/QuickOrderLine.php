<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\QuickOrderLineStatus;
use App\Models\Product;

/**
 * QO-05: one line of the preview. Money is in kopecks; `price` and `sum` are null for a viewer without prices, a price
 * on request and an unfound article.
 */
final readonly class QuickOrderLine
{
    /**
     * @param  int  $index  the position of the row the line was built from
     * @param  int|null  $qty  what «Добавить в корзину» asks the cart for
     * @param  bool  $hideQty  QO-04: «всё, что есть» — the number is not shown while the stock display is not exact
     * @param  list<string>  $notes
     */
    public function __construct(
        public int $index,
        public QuickOrderLineStatus $status,
        public string $sku,
        public ?string $name = null,
        public ?string $variantLabel = null,
        public ?string $url = null,
        public ?Product $product = null,
        public ?int $variantId = null,
        public ?string $unit = null,
        public ?int $price = null,
        public ?int $qty = null,
        public ?int $requested = null,
        public ?int $sum = null,
        public ?string $availability = null,
        public ?int $age = null,
        public array $notes = [],
        public bool $takeAll = false,
        public bool $editable = false,
        public bool $hideQty = false,
    ) {}
}
