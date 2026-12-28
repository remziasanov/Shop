<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Services\Stock\StockJournal;
use Carbon\CarbonInterface;
use Database\Factories\StockMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SJ-02: one change of `stock_qty` / `reserved_qty` of a unit (a product without variants or a variant). Rows are
 * written by {@see StockJournal} inside the transaction of the operation, never edited, and removed only by the
 * retention cleanup (SJ-16). (The name `StockChange` belongs to the order editor.)
 *
 * @property int $id
 * @property int|null $product_id
 * @property int|null $variant_id
 * @property bool $is_variant_row true for a row of a variant, also after the variant is gone
 * @property string $sku snapshot of the unit article
 * @property string|null $variant_label
 * @property StockMovementReason $reason
 * @property int|null $stock_before null: the unit is not tracked
 * @property int|null $stock_after
 * @property int $reserved_before
 * @property int $reserved_after
 * @property int $stock_delta
 * @property int $reserved_delta
 * @property StockDocumentType|null $source_type
 * @property int|null $source_id
 * @property string|null $source_number
 * @property int|null $user_id
 * @property StatusChangeSource $actor
 * @property string|null $comment
 * @property int|null $bundle_qty BN-36: how much of the movement went in bundles
 * @property string|null $bundle_skus
 * @property CarbonInterface $created_at
 */
class StockMovement extends Model
{
    /** @use HasFactory<StockMovementFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => StockMovementReason::class,
            'source_type' => StockDocumentType::class,
            'actor' => StatusChangeSource::class,
            'stock_before' => 'integer',
            'stock_after' => 'integer',
            'reserved_before' => 'integer',
            'reserved_after' => 'integer',
            'stock_delta' => 'integer',
            'reserved_delta' => 'integer',
            'product_id' => 'integer',
            'variant_id' => 'integer',
            'is_variant_row' => 'boolean',
            'source_id' => 'integer',
            'user_id' => 'integer',
            'created_at' => 'datetime',
        ];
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** SJ-07: what can be sold after this change; null for a unit without stock tracking. */
    public function availableAfter(): ?int
    {
        return $this->stock_after === null ? null : $this->stock_after - $this->reserved_after;
    }

    /** «Обращение Z-00042», «Приёмка ПР-000001», «Импорт №5»; null without a document. */
    public function documentTitle(): ?string
    {
        if ($this->source_type === null) {
            return null;
        }

        // API-07: «API: token name».
        if ($this->source_type === StockDocumentType::Api && $this->source_number !== null) {
            return __('api.source', ['name' => $this->source_number]);
        }

        return $this->source_type->label().' '.($this->source_number ?? '№'.$this->source_id);
    }
}
