<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CarrierCode;
use App\Enums\PickupPointType;
use Carbon\CarbonInterface;
use Database\Factories\PickupPointFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PP-02: the shop copy of a pickup point of a delivery service.
 *
 * @property int $id
 * @property CarrierCode $carrier
 * @property string $code
 * @property PickupPointType $type
 * @property string $name
 * @property string|null $region_code
 * @property string $city
 * @property string $city_key
 * @property string|null $carrier_city_code
 * @property string|null $postal_code
 * @property string $address
 * @property string $address_key
 * @property string|null $lat
 * @property string|null $lon
 * @property string|null $work_time
 * @property string|null $phone
 * @property string|null $note
 * @property int|null $max_weight_g
 * @property int|null $max_side_mm
 * @property bool|null $cash
 * @property bool|null $card
 * @property bool $is_active
 * @property bool $hidden_by_staff
 * @property int $sync_no
 * @property CarbonInterface|null $synced_at
 */
class PickupPoint extends Model
{
    /** @use HasFactory<PickupPointFactory> */
    use HasFactory;

    protected $fillable = ['carrier', 'code', 'type', 'name', 'region_code', 'city', 'city_key', 'carrier_city_code', 'postal_code', 'address', 'address_key', 'lat', 'lon', 'work_time', 'phone', 'note', 'max_weight_g', 'max_side_mm', 'cash', 'card', 'sync_no', 'synced_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'carrier' => CarrierCode::class,
            'type' => PickupPointType::class,
            'max_weight_g' => 'integer',
            'max_side_mm' => 'integer',
            'cash' => 'boolean',
            'card' => 'boolean',
            'is_active' => 'boolean',
            'hidden_by_staff' => 'boolean',
            'sync_no' => 'integer',
            'synced_at' => 'datetime',
        ];
    }
}
