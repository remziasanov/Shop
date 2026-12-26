<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\BundleItemVariantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BN-57: one allowed variant of a `list` row of a bundle composition. Written by {@see BundleEditor} only.
 *
 * @property int $id
 * @property int $bundle_item_id
 * @property int $variant_id
 */
class BundleItemVariant extends Model
{
    /** @use HasFactory<BundleItemVariantFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['bundle_item_id', 'variant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['bundle_item_id' => 'integer', 'variant_id' => 'integer'];
    }

    /**
     * @return BelongsTo<BundleItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(BundleItem::class, 'bundle_item_id');
    }
}
