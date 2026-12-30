<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use Carbon\CarbonInterface;
use Database\Factories\DeliveryRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DL-14: one request to a delivery service; no bodies, addresses, names, numbers or keys.
 *
 * @property int $id
 * @property string $carrier a carrier code or «dadata»
 * @property DeliveryRequestOperation $operation
 * @property DeliveryRequestOutcome $outcome
 * @property DeliveryFailureKind|null $failure_kind
 * @property int|null $http_status
 * @property int $duration_ms
 * @property int|null $order_id
 * @property int|null $shipment_id
 * @property int $unknown_codes status codes of a tracking answer the driver does not know (TK-03)
 * @property CarbonInterface|null $created_at
 */
class DeliveryRequest extends Model
{
    /** @use HasFactory<DeliveryRequestFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['carrier', 'operation', 'outcome', 'failure_kind', 'http_status', 'duration_ms', 'order_id', 'shipment_id', 'unknown_codes'];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'operation' => DeliveryRequestOperation::class,
            'outcome' => DeliveryRequestOutcome::class,
            'failure_kind' => DeliveryFailureKind::class,
            'http_status' => 'integer',
            'duration_ms' => 'integer',
            'order_id' => 'integer',
            'shipment_id' => 'integer',
            'unknown_codes' => 'integer',
        ];
    }
}
