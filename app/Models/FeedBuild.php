<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FeedBuildStatus;
use App\Enums\FeedBuildTrigger;
use Carbon\CarbonInterface;
use Database\Factories\FeedBuildFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One build of the YML feed (FD-09). Holds counters only, no product data.
 *
 * @property int $id
 * @property string $run
 * @property FeedBuildStatus $status
 * @property FeedBuildTrigger $trigger
 * @property int $cursor id of the last processed product
 * @property int $offers_count
 * @property array<string, int>|null $skipped number of skipped offers per reason
 * @property int|null $bytes
 * @property string|null $error
 * @property CarbonInterface $started_at
 * @property CarbonInterface|null $finished_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class FeedBuild extends Model
{
    /** @use HasFactory<FeedBuildFactory> */
    use HasFactory;

    protected $fillable = [
        'run', 'status', 'trigger', 'cursor', 'offers_count', 'skipped', 'bytes', 'error', 'started_at', 'finished_at',
    ];

    /** Longest `error` the varchar(255) column takes; MySQL strict mode rejects longer text. */
    public const ERROR_LIMIT = 255;

    /**
     * The only place that cuts the error message.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function error(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => $value === null ? null : mb_substr($value, 0, self::ERROR_LIMIT));
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'status' => FeedBuildStatus::class,
            'trigger' => FeedBuildTrigger::class,
            'cursor' => 'integer',
            'offers_count' => 'integer',
            'skipped' => 'array',
            'bytes' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
