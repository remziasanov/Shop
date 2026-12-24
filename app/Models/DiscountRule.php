<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DiscountRuleType;
use App\Enums\PromoScope;
use Carbon\CarbonInterface;
use Database\Factories\DiscountRuleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An automatic discount rule (TZ section 38, DS-02…DS-07). Service fields (`archived_at`) are not fillable.
 *
 * @property int $id
 * @property string $name for staff
 * @property string|null $public_name shown to the buyer
 * @property bool $is_active
 * @property CarbonInterface|null $archived_at
 * @property DiscountRuleType $type
 * @property string $value percent or rubles; for `nth_item` the percent X (decimal string)
 * @property int|null $buy_qty N of `nth_item`
 * @property int|null $max_repeats
 * @property PromoScope $scope
 * @property bool $include_subcategories
 * @property string|null $min_subtotal
 * @property int|null $min_qty
 * @property list<string>|null $channels OrderChannel values; empty = all
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $ends_at inclusive
 * @property int $priority smaller is calculated first
 * @property bool $stackable
 * @property bool $combines_with_promo
 * @property bool $applies_to_discounted
 * @property string|null $max_discount
 * @property bool $show_hint
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, DiscountRuleTarget> $targets
 * @property-read Collection<int, CustomerGroup> $groups
 */
class DiscountRule extends Model
{
    /** @use HasFactory<DiscountRuleFactory> */
    use HasFactory;

    protected $attributes = [
        'is_active' => false,
        'scope' => 'all',
        'include_subcategories' => true,
        'priority' => 100,
        'stackable' => false,
        'combines_with_promo' => false,
        'applies_to_discounted' => false,
        'show_hint' => true,
    ];

    protected $fillable = [
        'name', 'public_name', 'is_active', 'type', 'value', 'buy_qty', 'max_repeats', 'scope', 'include_subcategories',
        'min_subtotal', 'min_qty', 'channels', 'starts_at', 'ends_at', 'priority', 'stackable', 'combines_with_promo',
        'applies_to_discounted', 'max_discount', 'show_hint',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'archived_at' => 'datetime',
            'type' => DiscountRuleType::class,
            'value' => 'decimal:2',
            'buy_qty' => 'integer',
            'max_repeats' => 'integer',
            'scope' => PromoScope::class,
            'include_subcategories' => 'boolean',
            'min_subtotal' => 'decimal:2',
            'min_qty' => 'integer',
            'channels' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'priority' => 'integer',
            'stackable' => 'boolean',
            'combines_with_promo' => 'boolean',
            'applies_to_discounted' => 'boolean',
            'max_discount' => 'decimal:2',
            'show_hint' => 'boolean',
        ];
    }

    /**
     * Rules in force at the moment: active, not archived, inside their period (DS-02).
     *
     * @param  Builder<DiscountRule>  $query
     */
    public function scopeEffective(Builder $query, ?CarbonInterface $at = null): void
    {
        $at ??= now();

        $query->where('is_active', true)
            ->whereNull('archived_at')
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $at));
    }

    /**
     * @return HasMany<DiscountRuleTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(DiscountRuleTarget::class);
    }

    /**
     * @return HasMany<OrderDiscount, $this>
     */
    public function orderDiscounts(): HasMany
    {
        return $this->hasMany(OrderDiscount::class);
    }

    /**
     * DS-06.
     *
     * @return BelongsToMany<CustomerGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(CustomerGroup::class, 'discount_rule_group');
    }
}
