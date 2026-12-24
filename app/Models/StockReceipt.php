<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StockDocumentStatus;
use Carbon\CarbonInterface;
use Database\Factories\StockReceiptFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * RC-02: a receipt of goods. State, number, totals, `posted_*` and `version` are written by the receiving service only.
 *
 * @property int $id
 * @property string $number
 * @property StockDocumentStatus $status
 * @property string|null $supplier
 * @property string|null $supplier_doc_number
 * @property CarbonInterface|null $supplier_doc_date
 * @property string|null $comment
 * @property bool $update_costs
 * @property bool $start_tracking
 * @property int $items_count
 * @property int $units_count
 * @property string $total
 * @property int|null $created_by_user_id
 * @property int|null $updated_by_user_id
 * @property int|null $posted_by_user_id
 * @property CarbonInterface|null $posted_at
 * @property int|null $cancelled_by_user_id
 * @property CarbonInterface|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int $version
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property Collection<int, StockReceiptItem> $items
 */
class StockReceipt extends Model
{
    /** @use HasFactory<StockReceiptFactory> */
    use HasFactory;

    /** Column defaults, so a new model reads them before it is reloaded. */
    protected $attributes = ['status' => 'draft', 'update_costs' => false, 'start_tracking' => false, 'items_count' => 0, 'units_count' => 0, 'total' => '0.00', 'version' => 1];

    protected $fillable = ['supplier', 'supplier_doc_number', 'supplier_doc_date', 'comment', 'update_costs', 'start_tracking'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StockDocumentStatus::class,
            'supplier_doc_date' => 'date',
            'update_costs' => 'boolean',
            'start_tracking' => 'boolean',
            'items_count' => 'integer',
            'units_count' => 'integer',
            'total' => 'decimal:2',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<StockReceiptItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockReceiptItem::class, 'receipt_id')->orderBy('position')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }
}
