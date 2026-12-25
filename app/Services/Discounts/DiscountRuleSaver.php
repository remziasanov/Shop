<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\AuditAction;
use App\Enums\DiscountRuleType;
use App\Enums\DiscountTargetRole;
use App\Enums\OrderChannel;
use App\Enums\PromoScope;
use App\Enums\PromoTargetType;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\DiscountRuleTarget;
use App\Models\Product;
use App\Models\User;
use App\Rules\RublesAmount;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * DS-23: saves a rule from the admin form state with its groups and targets in one transaction, after checking it on the
 * server. Fields that do not belong to the chosen type are cleared.
 *
 * BT-02: a «together» rule also has `companion_ids`.
 *
 * State keys: name, public_name, is_active, type, value (percent or rubles), nth_percent, buy_qty, max_repeats, scope,
 * include_subcategories, category_ids, product_ids, brands, min_subtotal, min_qty, group_ids, channels, starts_at,
 * ends_at, priority, stackable, combines_with_promo, applies_to_discounted, max_discount, show_hint.
 */
final class DiscountRuleSaver
{
    /** DS-13. */
    public const MAX_ACTIVE = 200;

    /** BT-02: the most companion products of one rule. */
    public const MAX_COMPANIONS = 10;

    private const MAX_AMOUNT = '99999999.99';

    public function __construct(
        private readonly DiscountRuleRepository $repository,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly TogetherFeature $together,
    ) {}

    /**
     * @param  array<string, mixed>  $state
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function save(?DiscountRule $rule, array $state, User $actor): DiscountRule
    {
        $creating = $rule === null || ! $rule->exists;
        $this->authorize($actor, $creating ? 'discount_rules.create' : 'discount_rules.update');
        $data = $this->normalize($state);

        // BT-01: the kind is not offered while «Купите вместе» does not work; an existing rule of it stays editable.
        if ($data['attributes']['type'] === DiscountRuleType::Together && ! $this->together->enabled()
            && ($creating || $rule->type !== DiscountRuleType::Together)) {
            throw ValidationException::withMessages(['data.type' => __('discounts.errors.together_off')]);
        }

        $this->assertActiveLimit($data['attributes']['is_active'] && ($creating || ! $rule->is_active), $rule);

        $saved = DB::transaction(function () use ($rule, $data, $creating): DiscountRule {
            $model = $creating ? new DiscountRule : $rule;
            $model->fill($data['attributes']);
            $model->save();
            $model->groups()->sync($data['group_ids']);
            $model->targets()->delete();

            foreach ($data['targets'] as $target) {
                $model->targets()->create($target);
            }

            return $model->unsetRelation('targets')->unsetRelation('groups');
        });

        $this->repository->bump();
        $this->audit->record($creating ? AuditAction::DiscountRuleCreated : AuditAction::DiscountRuleUpdated, $actor, $saved, ['name' => $saved->name]);

        return $saved;
    }

    /**
     * A rule of the form state that is not saved (the preview, DS-24). Its id is above every stored one.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws ValidationException
     */
    public function draft(array $state, ?DiscountRule $record = null): DiscountRuleData
    {
        $data = $this->normalize($state);
        $rule = new DiscountRule;
        $rule->fill($data['attributes']);
        $rule->id = $record !== null ? (int) $record->id : PHP_INT_MAX;
        $rule->setRelation('targets', collect(array_map(fn (array $target): DiscountRuleTarget => new DiscountRuleTarget($target), $data['targets'])));
        $rule->setRelation('groups', CustomerGroup::query()->whereKey($data['group_ids'])->get());

        return $this->repository->fromModel($rule);
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function setActive(DiscountRule $rule, bool $active, User $actor): void
    {
        $this->authorize($actor, 'discount_rules.update');
        $this->assertActiveLimit($active && ! $rule->is_active, $rule);
        $rule->forceFill(['is_active' => $active])->save();
        $this->audit->record($active ? AuditAction::DiscountRuleEnabled : AuditAction::DiscountRuleDisabled, $actor, $rule, ['name' => $rule->name]);
    }

    /**
     * DS-18: a rule that is in orders cannot be deleted, only archived.
     *
     * @throws AuthorizationException
     */
    public function archive(DiscountRule $rule, User $actor): void
    {
        $this->authorize($actor, 'discount_rules.update');
        $rule->forceFill(['is_active' => false, 'archived_at' => now()])->save();
        $this->audit->record(AuditAction::DiscountRuleArchived, $actor, $rule, ['name' => $rule->name]);
    }

    /**
     * @throws AuthorizationException
     */
    public function delete(DiscountRule $rule, User $actor): void
    {
        $this->authorize($actor, 'discount_rules.delete');

        if ($rule->orderDiscounts()->exists()) {
            throw new AuthorizationException(__('discounts.errors.has_orders'));
        }

        $this->audit->record(AuditAction::DiscountRuleDeleted, $actor, $rule, ['name' => $rule->name]);
        $rule->delete();
        $this->repository->bump();
    }

    /**
     * A copy of the rule, switched off.
     *
     * @throws AuthorizationException
     */
    public function duplicate(DiscountRule $source, User $actor): DiscountRule
    {
        $this->authorize($actor, 'discount_rules.create');
        $state = $this->formState($source);
        $state['name'] = mb_substr($source->name.' '.__('discounts.admin.copy_suffix'), 0, 150);
        $state['is_active'] = false;

        return $this->save(null, $state, $actor);
    }

    /**
     * Form state of an existing rule.
     *
     * @return array<string, mixed>
     */
    public function formState(DiscountRule $rule): array
    {
        $rule->loadMissing(['targets', 'groups']);
        $targets = fn (PromoTargetType $type) => $rule->targets->where('role', DiscountTargetRole::Scope)->where('target_type', $type)->values();
        $nth = $rule->type === DiscountRuleType::NthItem;

        return [
            'name' => $rule->name,
            'public_name' => $rule->public_name,
            'is_active' => $rule->is_active,
            'type' => $rule->type->value,
            'value' => $nth ? null : $this->plain($rule->value),
            'nth_percent' => $nth ? (int) $rule->value : null,
            'buy_qty' => $rule->buy_qty,
            'max_repeats' => $rule->max_repeats,
            'scope' => $rule->scope->value,
            'include_subcategories' => $rule->include_subcategories,
            'category_ids' => $targets(PromoTargetType::Category)->map(fn (DiscountRuleTarget $t): int => (int) $t->target_id)->all(),
            'product_ids' => $targets(PromoTargetType::Product)->map(fn (DiscountRuleTarget $t): int => (int) $t->target_id)->all(),
            'brands' => $targets(PromoTargetType::Brand)->map(fn (DiscountRuleTarget $t): string => (string) $t->target_value)->all(),
            'companion_ids' => $rule->targets->where('role', DiscountTargetRole::Companion)->sortBy('id')->map(fn (DiscountRuleTarget $t): int => (int) $t->target_id)->values()->all(),
            'min_subtotal' => $this->plain($rule->min_subtotal),
            'min_qty' => $rule->min_qty,
            'group_ids' => $rule->groups->modelKeys(),
            'channels' => $rule->channels ?? [],
            'starts_at' => $rule->starts_at?->format('Y-m-d H:i:s'),
            'ends_at' => $rule->ends_at?->format('Y-m-d H:i:s'),
            'priority' => $rule->priority,
            'stackable' => $rule->stackable,
            'combines_with_promo' => $rule->combines_with_promo,
            'applies_to_discounted' => $rule->applies_to_discounted,
            'max_discount' => $this->plain($rule->max_discount),
            'show_hint' => $rule->show_hint,
        ];
    }

    /**
     * Notes that do not stop the save (DS-23).
     *
     * @return list<string>
     */
    public function warnings(DiscountRule $rule): array
    {
        $rule->loadMissing(['targets', 'groups']);
        $warnings = [];

        if (in_array($rule->type, [DiscountRuleType::Percent, DiscountRuleType::Together], true) && bccomp($rule->value, '50', 2) > 0) {
            $warnings[] = __('discounts.warnings.big_percent');
        }

        if ($rule->groups->contains(fn (CustomerGroup $group): bool => ! in_array($group->code, [CustomerGroup::GUEST, CustomerGroup::RETAIL], true))) {
            $warnings[] = __('discounts.warnings.wholesale_group');
        }

        if ($rule->combines_with_promo) {
            $warnings[] = __('discounts.warnings.combines_with_promo');
        }

        if ($rule->is_active && ! $rule->stackable) {
            $signature = fn (DiscountRule $r): string => $r->scope->value.':'.$r->targets->map(fn (DiscountRuleTarget $t): string => $t->target_id.'|'.$t->target_value)->sort()->implode(',');
            $same = DiscountRule::query()->where('is_active', true)->whereNull('archived_at')->where('stackable', false)
                ->where('id', '!=', $rule->id)->where('scope', $rule->scope->value)->with('targets')->get()
                ->first(fn (DiscountRule $other): bool => $signature($other) === $signature($rule)
                    && ($rule->starts_at === null || $other->ends_at === null || $other->ends_at >= $rule->starts_at)
                    && ($rule->ends_at === null || $other->starts_at === null || $other->starts_at <= $rule->ends_at));

            if ($same !== null) {
                $warnings[] = __('discounts.warnings.same_scope', ['name' => $same->name]);
            }
        }

        return $warnings;
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }

    private function assertActiveLimit(bool $turningOn, ?DiscountRule $rule): void
    {
        if (! $turningOn) {
            return;
        }

        $active = DiscountRule::query()->where('is_active', true)->whereNull('archived_at')
            ->when($rule?->exists, fn ($query) => $query->where('id', '!=', $rule->id))->count();

        if ($active >= self::MAX_ACTIVE) {
            throw ValidationException::withMessages(['data.is_active' => __('discounts.errors.active_limit', ['max' => self::MAX_ACTIVE])]);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{attributes: array<string, mixed>, group_ids: list<int>, targets: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function normalize(array $state): array
    {
        $type = DiscountRuleType::tryFrom((string) ($state['type'] ?? ''));
        $scope = PromoScope::tryFrom((string) ($state['scope'] ?? '')) ?? PromoScope::All;
        $errors = [];

        $name = trim((string) ($state['name'] ?? ''));
        $publicName = trim((string) ($state['public_name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150 || mb_strlen($publicName) > 80) {
            $errors['data.name'] = __('discounts.errors.name');
        }

        if ($type === null) {
            throw ValidationException::withMessages(['data.type' => __('discounts.errors.type')]);
        }

        $amount = function (string $key, bool $required) use ($state, &$errors): ?string {
            $raw = trim((string) ($state[$key] ?? ''));

            if ($raw === '') {
                if ($required) {
                    $errors['data.'.$key] = __('discounts.errors.value');
                }

                return null;
            }

            if (Validator::make([$key => $raw], [$key => [new RublesAmount]])->fails()) {
                $errors['data.'.$key] = __('discounts.errors.value');

                return null;
            }

            $kopecks = Money::fromRubles($raw);

            if ($kopecks <= 0 || bccomp(Money::toRubles($kopecks), self::MAX_AMOUNT, 2) > 0) {
                $errors['data.'.$key] = __('discounts.errors.value');

                return null;
            }

            return Money::toRubles($kopecks);
        };
        $integer = function (string $key, int $min, int $max, bool $required) use ($state, &$errors): ?int {
            $raw = trim((string) ($state[$key] ?? ''));

            if ($raw === '') {
                if ($required) {
                    $errors['data.'.$key] = __('discounts.errors.range', ['min' => $min, 'max' => $max]);
                }

                return null;
            }

            if (! ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
                $errors['data.'.$key] = __('discounts.errors.range', ['min' => $min, 'max' => $max]);

                return null;
            }

            return (int) $raw;
        };

        $buyQty = null;
        $maxRepeats = null;

        if ($type === DiscountRuleType::NthItem) {
            $value = $integer('nth_percent', 1, 100, true);
            $value = $value === null ? '0' : (string) $value;
            $buyQty = $integer('buy_qty', 1, 99, true);
            $maxRepeats = $integer('max_repeats', 1, 9999, false);
        } else {
            $value = $amount('value', true) ?? '0';
            $together = $type === DiscountRuleType::Together;

            if ($together) {
                $maxRepeats = $integer('max_repeats', 1, 9999, false);
            }

            if (($type === DiscountRuleType::Percent || $together) && bccomp($value, '100', 2) > 0) {
                $errors['data.value'] = __('discounts.errors.percent');
            }
        }

        $minSubtotal = $amount('min_subtotal', false);
        $maxDiscount = $amount('max_discount', false);
        $minQty = $type === DiscountRuleType::NthItem || $type === DiscountRuleType::Together ? null : $integer('min_qty', 1, 9999, false);
        $priority = $integer('priority', 0, 9999, false) ?? 100;
        $startsAt = $this->date($state['starts_at'] ?? null, false);
        $endsAt = $this->date($state['ends_at'] ?? null, true);

        if ($startsAt !== null && $endsAt !== null && $endsAt < $startsAt) {
            $errors['data.ends_at'] = __('discounts.errors.period');
        }

        $groupIds = CustomerGroup::query()->whereKey(array_map('intval', (array) ($state['group_ids'] ?? [])))->pluck('id')->all();

        if ($groupIds === []) {
            $errors['data.group_ids'] = __('discounts.errors.groups');
        }

        $targets = $this->targets($scope, $state);

        if ($scope !== PromoScope::All && $targets === []) {
            $errors['data.scope'] = __('discounts.errors.targets');
        }

        if ($type === DiscountRuleType::Together) {
            if (! in_array($scope, [PromoScope::Products, PromoScope::Categories], true)) {
                $errors['data.scope'] = __('discounts.errors.together_scope');
            }

            $companions = array_values(array_unique(array_filter(array_map('intval', (array) ($state['companion_ids'] ?? [])))));
            $found = Product::query()->whereKey($companions)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            if ($companions === [] || count($companions) > self::MAX_COMPANIONS || array_diff($companions, $found) !== []) {
                $errors['data.companion_ids'] = __('discounts.errors.companions', ['max' => self::MAX_COMPANIONS]);
            }

            foreach ($companions as $id) {
                $targets[] = ['target_type' => PromoTargetType::Product, 'target_id' => $id, 'target_value' => null, 'role' => DiscountTargetRole::Companion];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $channels = array_values(array_intersect(
            array_map(fn (OrderChannel $channel): string => $channel->value, OrderChannel::cases()),
            array_map('strval', (array) ($state['channels'] ?? [])),
        ));

        return [
            'attributes' => [
                'name' => $name,
                'public_name' => $publicName === '' ? null : $publicName,
                'is_active' => (bool) ($state['is_active'] ?? false),
                'type' => $type,
                'value' => $value,
                'buy_qty' => $buyQty,
                'max_repeats' => $maxRepeats,
                'scope' => $scope,
                'include_subcategories' => (bool) ($state['include_subcategories'] ?? true),
                'min_subtotal' => $minSubtotal,
                'min_qty' => $minQty,
                'channels' => $channels === [] ? null : $channels,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'priority' => $priority,
                'stackable' => (bool) ($state['stackable'] ?? false),
                'combines_with_promo' => (bool) ($state['combines_with_promo'] ?? false),
                'applies_to_discounted' => (bool) ($state['applies_to_discounted'] ?? false),
                'max_discount' => $maxDiscount,
                'show_hint' => (bool) ($state['show_hint'] ?? true),
            ],
            'group_ids' => array_values(array_map('intval', $groupIds)),
            'targets' => $targets,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<array<string, mixed>>
     */
    private function targets(PromoScope $scope, array $state): array
    {
        $type = $scope->targetType();

        if ($type === null) {
            return [];
        }

        if ($type === PromoTargetType::Brand) {
            $brands = array_values(array_unique(array_filter(array_map(fn ($b): string => trim((string) $b), (array) ($state['brands'] ?? [])), fn (string $b): bool => $b !== '')));

            return array_map(fn (string $brand): array => ['target_type' => $type, 'target_id' => null, 'target_value' => mb_substr($brand, 0, 255)], $brands);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($state[$type === PromoTargetType::Category ? 'category_ids' : 'product_ids'] ?? [])))));

        return array_map(fn (int $id): array => ['target_type' => $type, 'target_id' => $id, 'target_value' => null], $ids);
    }

    /** DS-02: the end is inclusive up to the second, so a time without seconds reaches :59. */
    private function date(mixed $value, bool $end): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }

        return $end && $date->second === 0 ? $date->setTime($date->hour, $date->minute, 59) : $date;
    }

    private function plain(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
