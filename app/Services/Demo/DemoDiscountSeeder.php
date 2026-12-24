<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\DiscountRuleType;
use App\Enums\PromoScope;
use App\Enums\PromoTargetType;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Services\Discounts\DiscountRuleRepository;
use Illuminate\Support\Facades\DB;

/**
 * Demo automatic discounts of version 3.2 (NF-96): four rules of different types, priorities and stacking flags, all
 * switched off; the general switch is not touched either. Idempotent by the internal name; a rule the owner has changed or
 * archived is left alone. `shop:demo --fresh` removes the rules; a rule that is in orders cannot be deleted (DS-18): it
 * is archived and marked in its internal name, so that the same run creates a new switched-off rule in its place.
 */
final class DemoDiscountSeeder
{
    public const NAME_PREFIX = 'Демо: ';

    public const ARCHIVED_SUFFIX = ' (архив)';

    public function __construct(private readonly DiscountRuleRepository $repository) {}

    public function run(): void
    {
        $groups = [CustomerGroup::guest()->id, CustomerGroup::retail()->id];
        $created = false;

        foreach ($this->rules() as [$attributes, $category]) {
            if (DiscountRule::query()->where('name', $attributes['name'])->exists()) {
                continue;
            }

            $categoryId = null;

            if ($category !== null) {
                $categoryId = Category::query()->where('slug', DemoCatalogSeeder::SLUG_PREFIX.$category)->value('id');

                if ($categoryId === null) {
                    continue;
                }
            }

            DB::transaction(function () use ($attributes, $categoryId, $groups): void {
                $rule = DiscountRule::query()->create($attributes + [
                    'is_active' => false,
                    'scope' => $categoryId === null ? PromoScope::All : PromoScope::Categories,
                ]);
                $rule->groups()->sync($groups);

                if ($categoryId !== null) {
                    $rule->targets()->create(['target_type' => PromoTargetType::Category, 'target_id' => (int) $categoryId, 'target_value' => null]);
                }
            });
            $created = true;
        }

        if ($created) {
            $this->repository->bump();
        }
    }

    public function fresh(): void
    {
        $rules = DiscountRule::query()->where('name', 'like', self::NAME_PREFIX.'%')->get();

        foreach ($rules as $rule) {
            if ($rule->orderDiscounts()->exists()) {
                $rule->forceFill([
                    'name' => str_ends_with($rule->name, self::ARCHIVED_SUFFIX) ? $rule->name : $rule->name.self::ARCHIVED_SUFFIX,
                    'is_active' => false,
                    'archived_at' => $rule->archived_at ?? now(),
                ])->save();

                continue;
            }

            $rule->delete();
        }

        if ($rules->isNotEmpty()) {
            $this->repository->bump();
        }
    }

    /**
     * [attributes, demo category key or null for the whole catalog].
     *
     * @return list<array{0: array<string, mixed>, 1: string|null}>
     */
    private function rules(): array
    {
        return [
            [[
                'name' => self::NAME_PREFIX.'2+1 на чехлы и стёкла', 'public_name' => '2+1 на аксессуары',
                'type' => DiscountRuleType::NthItem, 'value' => '100.00', 'buy_qty' => 2, 'priority' => 10,
            ], 'chehly'],
            [[
                'name' => self::NAME_PREFIX.'от 3 шт −7 % на посуду', 'public_name' => 'От 3 шт −7 %',
                'type' => DiscountRuleType::Percent, 'value' => '7.00', 'min_qty' => 3, 'priority' => 20, 'stackable' => true,
            ], 'posuda'],
            [[
                'name' => self::NAME_PREFIX.'−10 % от 5 000 ₽', 'public_name' => 'Скидка 10 % от 5 000 ₽',
                'type' => DiscountRuleType::Percent, 'value' => '10.00', 'min_subtotal' => '5000.00', 'priority' => 30,
            ], null],
            [[
                'name' => self::NAME_PREFIX.'−300 ₽ от 3 000 ₽', 'public_name' => '−300 ₽ от 3 000 ₽',
                'type' => DiscountRuleType::Fixed, 'value' => '300.00', 'min_subtotal' => '3000.00', 'priority' => 40,
                'stackable' => true, 'combines_with_promo' => true,
            ], null],
        ];
    }
}
