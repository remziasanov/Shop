<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\StocktakeItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * IV-03: a line of a stocktake: the snapshot (`book_qty`, `in_orders_qty`, `journal_mark`), the counted quantity and
 * what posting applied. The snapshot figures and the posting columns are written with `forceFill`.
 *
 * @property int $id
 * @property int $stocktake_id
 * @property int|null $product_id
 * @property int|null $variant_id
 * @property string $sku
 * @property string $name
 * @property string|null $variant_label
 * @property int|null $book_qty
 * @property int $in_orders_qty
 * @property int $journal_mark
 * @property int|null $counted_qty
 * @property int|null $posted_delta
 * @property CarbonInterface|null $posted_at
 * @property string|null $issue
 */
class StocktakeItem extends Model
{
    /** @use HasFactory<StocktakeItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $attributes = ['name' => '', 'in_orders_qty' => 0, 'journal_mark' => 0];

    protected $fillable = ['stocktake_id', 'product_id', 'variant_id', 'sku', 'name', 'variant_label', 'in_orders_qty', 'counted_qty', 'issue'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stocktake_id' => 'integer',
            'product_id' => 'integer',
            'variant_id' => 'integer',
            'book_qty' => 'integer',
            'in_orders_qty' => 'integer',
            'journal_mark' => 'integer',
            'counted_qty' => 'integer',
            'posted_delta' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Stocktake, $this>
     */
    public function stocktake(): BelongsTo
    {
        return $this->belongsTo(Stocktake::class);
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
}
