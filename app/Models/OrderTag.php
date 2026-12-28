<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\OrderTagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * AR-02: a tag put on a request (by a staff member or by a rule).
 *
 * @property int $order_id
 * @property int $tag_id
 * @property int|null $added_by_user_id
 * @property int|null $automation_rule_id
 * @property CarbonInterface $created_at
 */
#[Fillable(['order_id', 'tag_id', 'added_by_user_id', 'automation_rule_id', 'created_at'])]
class OrderTag extends Pivot
{
    /** @use HasFactory<OrderTagFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'order_tag';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'tag_id' => 'integer',
            'added_by_user_id' => 'integer',
            'automation_rule_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Tag, $this>
     */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_user_id');
    }

    /**
     * @return BelongsTo<AutomationRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }
}
