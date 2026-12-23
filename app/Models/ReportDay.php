<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasReportDay;
use Carbon\CarbonInterface;
use Database\Factories\ReportDayFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * RP-06, RP-07: the state of one day of the sales aggregates.
 *
 * @property int $id
 * @property string $day «Y-m-d» in the application time zone
 * @property CarbonInterface|null $dirty_at set while the day waits to be recalculated
 * @property CarbonInterface|null $computed_at
 * @property int $failed_attempts attempts since the last success
 * @property CarbonInterface|null $retry_after the job does not try the day before this
 */
class ReportDay extends Model
{
    /** @use HasFactory<ReportDayFactory> */
    use HasFactory, HasReportDay;

    public $timestamps = false;

    protected $fillable = ['day', 'dirty_at', 'computed_at', 'failed_attempts', 'retry_after'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['dirty_at' => 'datetime', 'computed_at' => 'datetime', 'failed_attempts' => 'integer', 'retry_after' => 'datetime'];
    }

    /**
     * Days that wait to be recalculated and are not backing off after a failure.
     *
     * @param  Builder<ReportDay>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->whereNotNull('dirty_at')
            ->where(fn (Builder $query) => $query->whereNull('retry_after')->orWhere('retry_after', '<=', now()));
    }
}
