<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\QuickOrderUploadStatus;
use Carbon\CarbonInterface;
use Database\Factories\QuickOrderUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * QO-03: a large quick order file processed by the queue; kept for 24 hours.
 *
 * @property int $id
 * @property int|null $customer_id null: a guest
 * @property int|null $cart_id
 * @property string $path
 * @property QuickOrderUploadStatus $status
 * @property int $rows_total
 * @property int $rows_done
 * @property array<string, mixed>|null $result
 * @property CarbonInterface $created_at
 */
#[Fillable(['customer_id', 'cart_id', 'path', 'status', 'rows_total', 'rows_done', 'result'])]
class QuickOrderUpload extends Model
{
    /** @use HasFactory<QuickOrderUploadFactory> */
    use HasFactory;

    protected $attributes = ['rows_total' => 0, 'rows_done' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'cart_id' => 'integer',
            'status' => QuickOrderUploadStatus::class,
            'rows_total' => 'integer',
            'rows_done' => 'integer',
            'result' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Cart, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }
}
