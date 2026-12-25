<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DiscountTargetRole;
use App\Enums\PromoTargetType;
use Database\Factories\DiscountRuleTargetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A category / product (`target_id`) or brand (`target_value`) a discount rule is limited to (DS-04).
 *
 * @property int $id
 * @property int $discount_rule_id
 * @property PromoTargetType $target_type
 * @property int|null $target_id
 * @property string|null $target_value
 * @property DiscountTargetRole $role
 */
class DiscountRuleTarget extends Model
{
    /** @use HasFactory<DiscountRuleTargetFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $attributes = ['role' => 'scope'];

    protected $fillable = ['discount_rule_id', 'target_type', 'target_id', 'target_value', 'role'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['discount_rule_id' => 'integer', 'target_type' => PromoTargetType::class, 'target_id' => 'integer', 'role' => DiscountTargetRole::class];
    }

    /**
     * @return BelongsTo<DiscountRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(DiscountRule::class, 'discount_rule_id');
    }
}
