<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryState;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentProblem;
use App\Enums\ShipmentState;
use Carbon\CarbonInterface;
use Database\Factories\ShipmentFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * SH-02: a shipment of an order. State and money are not mass assignable; the recipient is never stored here.
 *
 * @property int $id
 * @property string $uuid
 * @property int $order_id
 * @property CarrierCode $carrier
 * @property ShipmentEnvironment $environment
 * @property ShipmentState $state
 * @property bool $is_manual
 * @property string|null $carrier_ref
 * @property string|null $tracking_number
 * @property CarrierService|null $service
 * @property string|null $pickup_point_code
 * @property int|null $weight_g
 * @property string|null $declared_value
 * @property string $cod_amount
 * @property string|null $carrier_cost
 * @property DeliveryState|null $delivery_state
 * @property ShipmentProblem|null $problem
 * @property CarbonInterface|null $next_check_at
 * @property CarbonInterface|null $tracking_stopped_at
 * @property-read Order $order
 * @property-read Collection<int, ShipmentEvent> $events
 */
class Shipment extends Model
{
    /** @use HasFactory<ShipmentFactory> */
    use HasFactory;

    protected $fillable = ['uuid', 'order_id', 'carrier', 'environment', 'is_manual', 'carrier_ref', 'tracking_number', 'service', 'tariff_code', 'tariff_name', 'pickup_point_code', 'weight_g', 'length_mm', 'width_mm', 'height_mm', 'carrier_comment', 'notify_customer', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'carrier' => CarrierCode::class,
            'environment' => ShipmentEnvironment::class,
            'state' => ShipmentState::class,
            'is_manual' => 'boolean',
            'service' => CarrierService::class,
            'weight_g' => 'integer',
            'length_mm' => 'integer',
            'width_mm' => 'integer',
            'height_mm' => 'integer',
            'declared_value' => 'decimal:2',
            'cod_amount' => 'decimal:2',
            'carrier_cost' => 'decimal:2',
            'notify_customer' => 'boolean',
            'label_attempts' => 'integer',
            'delivery_state' => DeliveryState::class,
            'delivery_state_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'check_failures' => 'integer',
            'problem' => ShipmentProblem::class,
            'problem_at' => 'datetime',
            'problem_resolved_at' => 'datetime',
            'tracking_stopped_at' => 'datetime',
            'storage_until' => 'date',
            'arrived_notified_at' => 'datetime',
            'courier_notified_at' => 'datetime',
            'requested_at' => 'datetime',
            'registered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<ShipmentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class, 'shipment_id')->orderBy('happened_at');
    }
}
