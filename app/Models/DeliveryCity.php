<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DeliveryCityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PP-03: a city known from pickup points or address hints.
 *
 * @property int $id
 * @property string $region_code
 * @property string $name
 * @property string $city_key
 * @property string|null $postal_code
 * @property string|null $lat
 * @property string|null $lon
 * @property array<string, string>|null $carrier_codes
 * @property int $points_count
 */
class DeliveryCity extends Model
{
    /** @use HasFactory<DeliveryCityFactory> */
    use HasFactory;

    protected $fillable = ['region_code', 'name', 'city_key', 'postal_code', 'lat', 'lon', 'carrier_codes', 'points_count'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'carrier_codes' => 'array',
            'points_count' => 'integer',
        ];
    }
}
