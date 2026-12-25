<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Delivery\ZoneCatalog;
use Database\Factories\DeliveryZoneFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * DZ-04: a delivery zone; its places say which addresses it serves, its rates what delivery costs.
 *
 * @property int $id
 * @property string $name
 * @property bool $is_active
 * @property bool $is_default «Остальные адреса»; at most one zone
 * @property int $sort_order
 * @property-read Collection<int, DeliveryZonePlace> $places
 * @property-read Collection<int, DeliveryZoneRate> $rates
 */
class DeliveryZone extends Model
{
    /** @use HasFactory<DeliveryZoneFactory> */
    use HasFactory;

    protected $fillable = ['name', 'is_active', 'is_default', 'sort_order'];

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
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<DeliveryZonePlace, $this>
     */
    public function places(): HasMany
    {
        return $this->hasMany(DeliveryZonePlace::class, 'zone_id')->orderBy('id');
    }

    /**
     * @return HasMany<DeliveryZoneRate, $this>
     */
    public function rates(): HasMany
    {
        return $this->hasMany(DeliveryZoneRate::class, 'zone_id')->orderBy('id');
    }
}
