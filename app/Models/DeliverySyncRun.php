<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CarrierCode;
use App\Enums\SyncRunState;
use Carbon\CarbonInterface;
use Database\Factories\DeliverySyncRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PP-05: the report of one synchronisation of pickup points.
 *
 * @property int $id
 * @property CarrierCode $carrier
 * @property int $sync_no
 * @property SyncRunState $state
 * @property array<string, mixed>|null $cursor
 * @property int $loaded
 * @property int $added
 * @property int $updated
 * @property int $deactivated
 * @property int $skipped
 * @property int $attempts
 * @property string|null $error
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 */
class DeliverySyncRun extends Model
{
    /** @use HasFactory<DeliverySyncRunFactory> */
    use HasFactory;

    protected $fillable = ['carrier', 'sync_no', 'cursor', 'loaded', 'added', 'updated', 'deactivated', 'skipped', 'attempts', 'error', 'started_at', 'finished_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'carrier' => CarrierCode::class,
            'sync_no' => 'integer',
            'state' => SyncRunState::class,
            'cursor' => 'array',
            'loaded' => 'integer',
            'added' => 'integer',
            'updated' => 'integer',
            'deactivated' => 'integer',
            'skipped' => 'integer',
            'attempts' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
