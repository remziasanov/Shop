<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\AutomationTrigger;
use App\Enums\OrderType;
use App\Enums\TagKind;
use App\Enums\TagTone;
use App\Models\AutomationRule;
use App\Models\Tag;
use App\Models\User;
use App\Services\Users\PermissionService;

/**
 * NF-182: something to look at once tags and rules are switched on: three tags of each kind and two switched-off rules.
 * No switch is turned on. The rows are recognised by their «Демо:» names, so `--fresh` removes only them.
 */
final class DemoAutomationSeeder
{
    private const TAGS = [
        ['order', 'Демо: крупный', 'warning'],
        ['order', 'Демо: срочно', 'danger'],
        ['order', 'Демо: подарок', 'success'],
        ['customer', 'Демо: VIP', 'primary'],
        ['customer', 'Демо: опт', 'info'],
        ['customer', 'Демо: постоянный', 'gray'],
    ];

    private const RULES = ['Демо: новый заказ → чат', 'Демо: крупный заказ → метка'];

    public function run(): void
    {
        foreach (self::TAGS as $position => [$kind, $name, $tone]) {
            Tag::query()->firstOrCreate(['kind' => TagKind::from($kind), 'name' => $name], ['tone' => TagTone::from($tone), 'position' => $position]);
        }

        $big = Tag::query()->where('kind', TagKind::Order->value)->where('name', self::TAGS[0][1])->value('id');
        $rules = [
            [AutomationTrigger::OrderCreated, ['types' => [OrderType::Order->value]], [['type' => 'notify_telegram', 'to' => 'chat']]],
            [AutomationTrigger::OrderTotalReached, ['types' => [OrderType::Order->value], 'total_from' => '50000.00'], [['type' => 'add_tag', 'tag_id' => (int) $big]]],
        ];

        // AR-08: a rule without an author shows «автор без прав»; an administrator with the rights signs the demo rules.
        $author = $this->author();

        foreach ($rules as $index => [$trigger, $conditions, $actions]) {
            $existing = AutomationRule::query()->where('name', self::RULES[$index])->first();

            if ($existing !== null) {
                // Seeded before the first administrator existed: a later run signs it.
                if ($existing->created_by_user_id === null && $author !== null) {
                    $existing->forceFill(['created_by_user_id' => $author->id])->save();
                }

                continue;
            }

            (new AutomationRule)->forceFill(['name' => self::RULES[$index], 'trigger' => $trigger, 'conditions' => $conditions, 'actions' => $actions, 'is_active' => false, 'position' => $index, 'created_by_user_id' => $author?->id])->save();
        }
    }

    /** The first active user who may manage rules and do what the demo rules do; null before there is one. */
    private function author(): ?User
    {
        $permissions = app(PermissionService::class);

        return User::query()->where('is_active', true)->orderBy('id')->get()
            ->first(fn (User $user): bool => $permissions->allowsAll($user, ['automation_rules.manage', 'orders.update']));
    }

    public function fresh(): void
    {
        AutomationRule::query()->whereIn('name', self::RULES)->get()->each->delete();
        Tag::query()->whereIn('name', array_column(self::TAGS, 1))->delete();
    }
}
