<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryKind;
use App\Enums\DeliveryPriceSource;
use Carbon\CarbonInterface;
use Database\Factories\OrderDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DL-12: delivery data of an order of a zones or carrier method. Written only by the order services; money, source and confirmation are not mass assignable.
 *
 * @property int $id
 * @property int $order_id
 * @property DeliveryKind $kind
 * @property string $method_code
 * @property CarrierCode|null $carrier
 * @property CarrierService|null $service
 * @property string|null $tariff_code
 * @property string|null $tariff_name
 * @property int|null $zone_id
 * @property string|null $zone_name
 * @property string|null $region_code
 * @property string|null $city
 * @property string|null $city_key
 * @property string|null $postal_code
 * @property string|null $carrier_city_code
 * @property int|null $pickup_point_id
 * @property string|null $pickup_point_code
 * @property array<string, mixed>|null $pickup_point
 * @property CarbonInterface|null $pickup_point_gone_at
 * @property int|null $weight_g
 * @property int|null $length_mm
 * @property int|null $width_mm
 * @property int|null $height_mm
 * @property string|null $carrier_price decimal string
 * @property string|null $calculated_price decimal string
 * @property DeliveryPriceSource $price_source
 * @property bool $price_confirmed
 * @property int|null $days_min
 * @property int|null $days_max
 * @property CarbonInterface|null $calculated_at
 * @property-read Order $order
 */
class OrderDelivery extends Model
{
    /** @use HasFactory<OrderDeliveryFactory> */
    use HasFactory;

    protected $fillable = ['order_id', 'kind', 'method_code', 'carrier', 'service', 'tariff_code', 'tariff_name', 'zone_id', 'zone_name', 'region_code', 'city', 'city_key', 'postal_code', 'carrier_city_code', 'pickup_point_id', 'pickup_point_code', 'pickup_point', 'weight_g', 'length_mm', 'width_mm', 'height_mm', 'days_min', 'days_max', 'calculated_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'kind' => DeliveryKind::class,
            'carrier' => CarrierCode::class,
            'service' => CarrierService::class,
            'zone_id' => 'integer',
            'pickup_point_id' => 'integer',
            'pickup_point' => 'array',
            'pickup_point_gone_at' => 'datetime',
            'weight_g' => 'integer',
            'length_mm' => 'integer',
            'width_mm' => 'integer',
            'height_mm' => 'integer',
            'carrier_price' => 'decimal:2',
            'calculated_price' => 'decimal:2',
            'price_source' => DeliveryPriceSource::class,
            'price_confirmed' => 'boolean',
            'days_min' => 'integer',
            'days_max' => 'integer',
            'calculated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
