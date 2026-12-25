<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DeliveryState;
use Carbon\CarbonInterface;
use Database\Factories\ShipmentEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * TK-02: one tracking event of a shipment.
 *
 * @property int $id
 * @property int $shipment_id
 * @property DeliveryState $delivery_state
 * @property string $code
 * @property string|null $text
 * @property string|null $place
 * @property CarbonInterface $happened_at
 * @property CarbonInterface|null $created_at
 * @property-read Shipment $shipment
 */
class ShipmentEvent extends Model
{
    /** @use HasFactory<ShipmentEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['shipment_id', 'delivery_state', 'code', 'text', 'place', 'happened_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shipment_id' => 'integer',
            'delivery_state' => DeliveryState::class,
            'happened_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
