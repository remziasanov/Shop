<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\WebhookStockMarkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WH-10: a stock unit whose figures changed since the last collection.
 *
 * @property int $id
 * @property int $product_id
 * @property int $variant_key COALESCE(variant_id, 0)
 * @property CarbonInterface $marked_at
 */
#[Fillable(['product_id', 'variant_key', 'marked_at'])]
class WebhookStockMark extends Model
{
    /** @use HasFactory<WebhookStockMarkFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'variant_key' => 'integer',
            'marked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
