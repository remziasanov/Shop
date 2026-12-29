<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use Carbon\CarbonInterface;
use Database\Factories\AutomationRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * AR-07: one run of a rule for one subject and event key (unique, so actions are done once).
 *
 * @property int $id
 * @property int $automation_rule_id
 * @property AutomationTrigger $event
 * @property string $subject_type
 * @property int $subject_id
 * @property string $event_key
 * @property AutomationRunResult|null $result null while the actions run
 * @property array<int|string, mixed>|null $results codes of the action results, no texts
 * @property CarbonInterface $created_at
 */
#[Fillable(['automation_rule_id', 'event', 'subject_type', 'subject_id', 'event_key', 'result', 'results', 'created_at'])]
class AutomationRun extends Model
{
    /** @use HasFactory<AutomationRunFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'automation_rule_id' => 'integer',
            'event' => AutomationTrigger::class,
            'subject_id' => 'integer',
            'result' => AutomationRunResult::class,
            'results' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<AutomationRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }
}
