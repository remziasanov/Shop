<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ZonePlaceType;
use App\Services\Delivery\ZoneCatalog;
use Database\Factories\DeliveryZonePlaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DZ-04: one place of a zone. `region_code` is empty for a postal prefix, `value` is empty for a whole region.
 *
 * @property int $id
 * @property int $zone_id
 * @property ZonePlaceType $type
 * @property string $region_code
 * @property string $value city key or postal prefix
 * @property-read DeliveryZone $zone
 */
class DeliveryZonePlace extends Model
{
    /** @use HasFactory<DeliveryZonePlaceFactory> */
    use HasFactory;

    protected $fillable = ['zone_id', 'type', 'region_code', 'value'];

    protected static function booted(): void
    {
        // DZ-04: the cached zones follow every change.
        static::saved(fn () => app(ZoneCatalog::class)->flush());
        static::deleted(fn () => app(ZoneCatalog::class)->flush());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'zone_id' => 'integer',
            'type' => ZonePlaceType::class,
        ];
    }

    /**
     * @return BelongsTo<DeliveryZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'zone_id');
    }
}
