<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AutomationDisableReason;
use App\Enums\AutomationTrigger;
use App\Services\Automation\AutomationRuleIndex;
use Carbon\CarbonInterface;
use Database\Factories\AutomationRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * AR-03: «когда случилось А — сделай Б». Saved through the rules service only.
 *
 * @property int $id
 * @property string $name
 * @property AutomationTrigger $trigger
 * @property array<string, mixed> $conditions
 * @property list<array<string, mixed>> $actions
 * @property bool $is_active
 * @property int $position
 * @property int $fired_count
 * @property CarbonInterface|null $last_fired_at
 * @property int $failures_in_row
 * @property CarbonInterface|null $paused_until
 * @property AutomationDisableReason|null $disabled_reason
 * @property int|null $round_robin_cursor
 * @property int|null $created_by_user_id
 */
#[Fillable(['name', 'trigger', 'conditions', 'actions', 'is_active', 'position'])]
class AutomationRule extends Model
{
    /** @use HasFactory<AutomationRuleFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // AR-05: the cached index of the active rules follows every change.
        static::saved(fn () => AutomationRuleIndex::forget());
        static::deleted(fn () => AutomationRuleIndex::forget());
    }

    protected $attributes = ['is_active' => false, 'position' => 0, 'fired_count' => 0, 'failures_in_row' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trigger' => AutomationTrigger::class,
            'conditions' => 'array',
            'actions' => 'array',
            'is_active' => 'boolean',
            'position' => 'integer',
            'fired_count' => 'integer',
            'last_fired_at' => 'datetime',
            'failures_in_row' => 'integer',
            'paused_until' => 'datetime',
            'disabled_reason' => AutomationDisableReason::class,
            'round_robin_cursor' => 'integer',
            'created_by_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<AutomationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }
}
