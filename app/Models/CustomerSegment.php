<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SegmentBuildState;
use Carbon\CarbonInterface;
use Database\Factories\CustomerSegmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
 * @property string|null $build_token the running build (SG-05)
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
     * The members of the current build; load the segment before using it.
     *
     * @return BelongsToMany<Customer, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Customer::class, 'customer_segment_members', 'segment_id', 'customer_id')
            ->wherePivot('build_no', $this->build_no);
    }

    /**
     * @return HasMany<PromoCode, $this>
     */
    public function promoCodes(): HasMany
    {
        return $this->hasMany(PromoCode::class, 'segment_id');
    }

    /**
     * @return HasMany<Mailing, $this>
     */
    public function mailings(): HasMany
    {
        return $this->hasMany(Mailing::class, 'segment_id');
    }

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
