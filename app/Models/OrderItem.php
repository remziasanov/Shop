<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PriceSource;
use App\Services\Stock\StockRow;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Snapshot of a product in a request. `stock_applied_qty` is technical (D-046).
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $product_id
 * @property int|null $variant_id
 * @property string $sku
 * @property string|null $variant_label snapshot «Цвет: красный, Размер: M» (VR-12)
 * @property string|null $barcode snapshot of the variant barcode
 * @property string $name
 * @property string $unit
 * @property string|null $price
 * @property int $qty
 * @property string|null $total
 * @property PriceSource|null $price_source GP-12: where the unit price came from
 * @property int|null $tier_min_qty GP-12: the tier the price comes from
 * @property string|null $retail_price GP-12: the retail price at the time of the order (decimal string)
 * @property string $promo_discount PM-18: this line's share of the promo discount (decimal string)
 * @property string $auto_discount DS-18: this line's share of the automatic discounts (decimal string)
 * @property string|null $cost_price RP-05: purchase price of a unit when the position was added (null for older rows)
 * @property int $stock_applied_qty
 * @property int|null $weight_g WD-05: weight of a unit when the position was added (not mass assignable)
 * @property int|null $length_mm WD-05
 * @property int|null $width_mm
 * @property int|null $height_mm
 * @property int $returned_qty RT-05: units of this position in posted returns (written by the return service)
 * @property string|null $bundle_choice BN-66: «product:variant,…» chosen in a bundle line; not mass assignable
 * @property bool $is_bundle BN-32: the line is a bundle; its snapshot is in `components`, it has no stock of its own
 * @property-read Collection<int, OrderItemComponent> $components
 * @property-read Order $order
 * @property-read Product|null $product
 * @property-read ProductVariant|null $variant
 * @property string $points_discount LP-16
 * @property int|null $price_list_id CP-02
 * @property string|null $price_list_name snapshot of the price list name (CP-10)
 */
class OrderItem extends Model implements StockRow
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /** Column default, so a new model reads it before it is reloaded. */
    protected $attributes = ['auto_discount' => '0.00', 'returned_qty' => 0, 'is_bundle' => false];

    protected $fillable = ['order_id', 'product_id', 'variant_id', 'sku', 'variant_label', 'barcode', 'name', 'unit', 'price', 'qty', 'total',
        'price_source', 'tier_min_qty', 'retail_price', 'promo_discount', 'cost_price',
    ];

    /** RP-05, NF-82: the purchase price never leaves the server through array or JSON forms. */
    protected $hidden = ['cost_price'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'points_discount' => 'decimal:2',
            'price_list_id' => 'integer',
            'price' => 'decimal:2',
            'total' => 'decimal:2',
            'qty' => 'integer',
            'auto_discount' => 'decimal:2',
            'price_source' => PriceSource::class,
            'tier_min_qty' => 'integer',
            'retail_price' => 'decimal:2',
            'promo_discount' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'stock_applied_qty' => 'integer',
            'is_bundle' => 'boolean',
            'returned_qty' => 'integer',
            'weight_g' => 'integer',
            'length_mm' => 'integer',
            'width_mm' => 'integer',
            'height_mm' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class)->withTrashed();
    }

    /**
     * BN-32: the composition snapshot of a bundle line.
     *
     * @return HasMany<OrderItemComponent, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(OrderItemComponent::class)->orderBy('position')->orderBy('id');
    }

    public function stockRowProductId(): ?int
    {
        return $this->product_id;
    }

    public function stockRowVariantId(): ?int
    {
        return $this->variant_id;
    }

    public function stockRowVariantLabel(): ?string
    {
        return $this->variant_label;
    }

    public function stockRowQty(): int
    {
        return (int) $this->qty;
    }

    public function stockRowApplied(): int
    {
        return (int) $this->stock_applied_qty;
    }

    public function markStockApplied(int $qty): void
    {
        $this->stock_applied_qty = $qty;
        $this->save();
    }

    /**
     * The name with the variant snapshot, «Футболка (Цвет: красный, Размер: M)» (VR-12); the plain name without one.
     */
    public function displayName(): string
    {
        return $this->variant_label !== null && $this->variant_label !== '' ? $this->name.' ('.$this->variant_label.')' : $this->name;
    }

    /**
     * CP-10.
     *
     * @return BelongsTo<PriceList, $this>
     */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /**
     * GP-12, CP-10: where the unit price came from; the name of the price list is a snapshot and survives its deletion.
     */
    public function priceSourceName(): ?string
    {
        return match (true) {
            $this->price_source === null => null,
            $this->price_source === PriceSource::Tier && $this->tier_min_qty !== null => __('admin_group_prices.order.tier', ['qty' => $this->tier_min_qty]),
            $this->price_source === PriceSource::Contract && $this->price_list_name !== null => __('b2b.order.contract', ['name' => $this->price_list_name]),
            default => $this->price_source->label(),
        };
    }
}
