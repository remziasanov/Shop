<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DeliveryZoneRateFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DZ-05: the price of a zones method in a zone up to a weight. Money is not mass assignable (NF-134).
 *
 * @property int $id
 * @property int $zone_id
 * @property string $method_code
 * @property int|null $weight_to_g upper bound, grams; null = any weight
 * @property string $price decimal string
 * @property int|null $days_min
 * @property int|null $days_max
 * @property string|null $extra_per_kg decimal string
 * @property-read DeliveryZone $zone
 */
class DeliveryZoneRate extends Model
{
    /** @use HasFactory<DeliveryZoneRateFactory> */
    use HasFactory;

    protected $fillable = ['zone_id', 'method_code', 'weight_to_g', 'days_min', 'days_max'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'zone_id' => 'integer',
            'price' => 'decimal:2',
            'days_min' => 'integer',
            'days_max' => 'integer',
            'extra_per_kg' => 'decimal:2',
        ];
    }

    /**
     * «Any weight» is null for the code and 0 in the table.
     *
     * @return Attribute<int|null, int|null>
     */
    protected function weightToG(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): ?int => (int) $value === 0 ? null : (int) $value,
            set: fn (?int $value): int => (int) $value,
        );
    }

    /**
     * @return BelongsTo<DeliveryZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'zone_id');
    }
}
