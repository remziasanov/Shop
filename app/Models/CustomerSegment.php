<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SegmentBuildState;
use Carbon\CarbonInterface;
use Database\Factories\CustomerSegmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved selection of customers (SG-02). Counters and the build state are written by the build job only.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property list<array<string, mixed>> $conditions
 * @property bool $is_active
 * @property int|null $members_count
 * @property CarbonInterface|null $built_at
 * @property int $build_no
 * @property SegmentBuildState $build_state
 * @property CarbonInterface|null $build_started_at
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class CustomerSegment extends Model
{
    /** @use HasFactory<CustomerSegmentFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['build_no' => 0, 'build_state' => 'idle', 'is_active' => true];

    protected $fillable = [
        'name',
        'description',
        'conditions',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'is_active' => 'boolean',
            'members_count' => 'integer',
            'built_at' => 'datetime',
            'build_no' => 'integer',
            'build_state' => SegmentBuildState::class,
            'build_started_at' => 'datetime',
        ];
    }
}
