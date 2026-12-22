<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProductRelationType;
use Database\Factories\ProductRelationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A manual link «product -> related product» of one kind (RL-02).
 *
 * @property int $id
 * @property int $product_id
 * @property int $related_product_id
 * @property ProductRelationType $type
 * @property int $sort_order
 */
class ProductRelation extends Model
{
    /** @use HasFactory<ProductRelationFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['product_id', 'related_product_id', 'type', 'sort_order'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ProductRelationType::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function relatedProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'related_product_id');
    }
}
