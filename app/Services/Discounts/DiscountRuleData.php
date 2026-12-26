<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountRuleType;
use App\Enums\DiscountTargetRole;
use App\Enums\OrderChannel;
use App\Enums\PromoScope;
use App\Enums\PromoTargetType;
use App\Models\DiscountRule;
use App\Models\DiscountRuleTarget;
use App\Support\Money;

/**
 * A rule as plain values (the cached form of DS-13). `value` is the percent × 100 for `percent` and `nth_item`, kopecks
 * for `fixed`. `categoryIds` of the engine are the target categories already extended with their subcategories.
 */
final readonly class DiscountRuleData
{
    /**
     * @param  list<int>  $categoryIds
     * @param  list<int>  $productIds
     * @param  list<string>  $brands  lower case, trimmed
     * @param  list<int>  $groupIds
     * @param  list<string>  $channels  empty = every channel
     * @param  list<int>  $companionIds  BT-02: the companion products of a «together» rule, in the order of the list
     */
    public function __construct(
        public int $id,
        public ?string $publicName,
        public DiscountRuleType $type,
        public int $value,
        public string $rawValue,
        public ?int $buyQty,
        public ?int $maxRepeats,
        public PromoScope $scope,
        public bool $includeSubcategories,
        public array $categoryIds,
        public array $productIds,
        public array $brands,
        public ?int $minSubtotal,
        public ?int $minQty,
        public array $groupIds,
        public array $channels,
        public ?int $startsAt,
        public ?int $endsAt,
        public int $priority,
        public bool $stackable,
        public bool $combinesWithPromo,
        public bool $appliesToDiscounted,
        public ?int $maxDiscount,
        public bool $showHint,
        public array $companionIds = [],
    ) {}

    /** The rule with its targets and groups (they must be loaded). */
    public static function fromModel(DiscountRule $rule): self
    {
        $scoped = $rule->targets->where('role', DiscountTargetRole::Scope);
        $ids = fn (PromoTargetType $type): array => array_values($scoped->where('target_type', $type)->map(fn (DiscountRuleTarget $t): int => (int) $t->target_id)->all());
        $companions = array_values($rule->targets->where('role', DiscountTargetRole::Companion)->sortBy(fn (DiscountRuleTarget $t): int => (int) $t->id)
            ->map(fn (DiscountRuleTarget $t): int => (int) $t->target_id)->all());

        return new self(
            (int) $rule->id,
            $rule->public_name,
            $rule->type,
            Money::fromRubles($rule->value),
            (string) $rule->value,
            $rule->buy_qty,
            $rule->max_repeats,
            $rule->scope,
            $rule->include_subcategories,
            $ids(PromoTargetType::Category),
            $ids(PromoTargetType::Product),
            array_values($scoped->where('target_type', PromoTargetType::Brand)->map(fn (DiscountRuleTarget $t): string => mb_strtolower(trim((string) $t->target_value)))->all()),
            $rule->min_subtotal === null ? null : Money::fromRubles($rule->min_subtotal),
            $rule->min_qty,
            array_values($rule->groups->modelKeys()),
            $rule->channels ?? [],
            $rule->starts_at?->getTimestamp(),
            $rule->ends_at?->getTimestamp(),
            $rule->priority,
            $rule->stackable,
            $rule->combines_with_promo,
            $rule->applies_to_discounted,
            $rule->max_discount === null ? null : Money::fromRubles($rule->max_discount),
            $rule->show_hint,
            $companions,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...get_object_vars($this),
            'type' => $this->type->value,
            'scope' => $this->scope->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $data['type'] = DiscountRuleType::from($data['type']);
        $data['scope'] = PromoScope::from($data['scope']);

        return new self(...$data);
    }

    /**
     * @param  list<int>  $categoryIds
     */
    public function withCategoryIds(array $categoryIds): self
    {
        return new self(...[...get_object_vars($this), 'categoryIds' => $categoryIds]);
    }

    /** DS-02: the name shown to the buyer. */
    public function name(): string
    {
        return $this->publicName !== null && $this->publicName !== '' ? $this->publicName : __('discounts.default_public_name');
    }

    public function hasChannel(OrderChannel $channel): bool
    {
        return $this->channels === [] || in_array($channel->value, $this->channels, true);
    }

    public function isLiveAt(int $timestamp): bool
    {
        return ($this->startsAt === null || $this->startsAt <= $timestamp) && ($this->endsAt === null || $this->endsAt >= $timestamp);
    }

    /** BT-02: whether the product is a companion of a «together» rule. */
    public function isCompanion(int $productId): bool
    {
        return $this->type === DiscountRuleType::Together && in_array($productId, $this->companionIds, true);
    }

    /** DS-04: whether the row is inside the scope. A limited scope without targets never matches. */
    public function inScope(int $productId, ?int $categoryId, ?string $brand): bool
    {
        return match ($this->scope) {
            PromoScope::All => true,
            PromoScope::Categories => $categoryId !== null && in_array($categoryId, $this->categoryIds, true),
            PromoScope::Products => in_array($productId, $this->productIds, true),
            PromoScope::Brands => $brand !== null && in_array(mb_strtolower(trim($brand)), $this->brands, true),
        };
    }

    public function hasTargets(): bool
    {
        if ($this->type === DiscountRuleType::Together && $this->companionIds === []) {
            return false;
        }

        return match ($this->scope) {
            PromoScope::All => true,
            PromoScope::Categories => $this->categoryIds !== [],
            PromoScope::Products => $this->productIds !== [],
            PromoScope::Brands => $this->brands !== [],
        };
    }
}
