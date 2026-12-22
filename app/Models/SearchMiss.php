<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\SearchMissFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A search that found nothing, aggregated by the normalized query (SR-05). No visitor data.
 *
 * @property int $id
 * @property string $query
 * @property int $hits
 * @property CarbonInterface $last_seen_at
 * @property CarbonInterface|null $created_at
 */
class SearchMiss extends Model
{
    /** @use HasFactory<SearchMissFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['query', 'hits', 'last_seen_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hits' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }
}
