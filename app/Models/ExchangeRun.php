<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExchangeDirection;
use App\Enums\ExchangeRunState;
use Carbon\CarbonInterface;
use Database\Factories\ExchangeRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * IX-10: one run of the exchange (an import of a source or an order export).
 *
 * @property int $id
 * @property int|null $exchange_source_id null: an order export
 * @property ExchangeDirection $direction
 * @property ExchangeRunState $state
 * @property int|null $import_id
 * @property int|null $export_id
 * @property int|null $bytes
 * @property int|null $rows
 * @property string|null $message_key
 * @property CarbonInterface $started_at
 * @property CarbonInterface|null $finished_at
 */
#[Fillable(['exchange_source_id', 'direction', 'state', 'import_id', 'export_id', 'bytes', 'rows', 'message_key', 'started_at', 'finished_at'])]
class ExchangeRun extends Model
{
    /** @use HasFactory<ExchangeRunFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exchange_source_id' => 'integer',
            'direction' => ExchangeDirection::class,
            'state' => ExchangeRunState::class,
            'import_id' => 'integer',
            'export_id' => 'integer',
            'bytes' => 'integer',
            'rows' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ExchangeSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ExchangeSource::class, 'exchange_source_id');
    }

    /**
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /**
     * @return BelongsTo<Export, $this>
     */
    public function export(): BelongsTo
    {
        return $this->belongsTo(Export::class);
    }
}
