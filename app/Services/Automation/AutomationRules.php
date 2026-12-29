<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AuditAction;
use App\Enums\AutomationAction;
use App\Enums\AutomationTrigger;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TagKind;
use App\Enums\TagTone;
use App\Models\AutomationRule;
use App\Models\Tag;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\Webhooks\WebhookFeatures;
use App\Services\Tags\TagFeatures;
use App\Services\Tags\Tags;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\LowStockThreshold;
use App\Settings\NotificationSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * AR-03, AR-08, AR-09: the only writer of the rules. Creating, changing or switching on a rule needs
 * `automation_rules.manage` and the staff right of every action in it (RB-08); switching off and deleting needs
 * `automation_rules.manage` only. A rule runs as the system and keeps running when its author loses the rights.
 */
final class AutomationRules
{
    public const LIMIT = 30;

    public const MAX_ACTIONS = 5;

    public const MAX_TEXT = 300;

    public const MAX_STAFF_EMAILS = 5;

    public const MAX_TURNS = 10;

    public const PRESETS = ['new_order_chat', 'big_order_tag', 'low_stock_mail', 'new_wholesale_tag', 'new_order_turns'];

    private const AMOUNT = '/^\d{1,9}([.,]\d{1,2})?$/';

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly Tags $tags,
    ) {}

    /**
     * @param  array<string, mixed>  $data  name, trigger, conditions, actions, is_active
     */
    public function create(User $actor, array $data): AutomationRule
    {
        $this->authorize($actor);

        if (AutomationRule::query()->count() >= self::LIMIT) {
            $this->fail('name', __('automation.errors.limit', ['limit' => self::LIMIT]));
        }

        $values = $this->validate($data, null);
        $this->authorizeActions($actor, $values['actions']);

        return DB::transaction(function () use ($actor, $values): AutomationRule {
            $rule = new AutomationRule;
            $rule->forceFill($values + ['created_by_user_id' => $actor->id, 'position' => (int) AutomationRule::query()->max('position') + 1])->save();
            $this->audit->record(AuditAction::AutomationRuleCreated, $actor, $rule, ['name' => $rule->name]);

            return $rule;
        });
    }

    /**
     * @param  array<string, mixed>  $data  any of name, trigger, conditions, actions, is_active
     */
    public function update(User $actor, AutomationRule $rule, array $data): AutomationRule
    {
        $this->authorize($actor);
        $values = $this->validate($data + [
            'name' => $rule->name,
            'trigger' => $rule->trigger->value,
            'conditions' => $rule->conditions,
            'actions' => $rule->actions,
            'is_active' => $rule->is_active,
        ], $rule);
        $this->authorizeActions($actor, $values['actions']);

        DB::transaction(function () use ($actor, $rule, $values): void {
            $rule->forceFill($values + ['failures_in_row' => 0, 'paused_until' => null]);

            if ($values['is_active']) {
                $rule->forceFill(['disabled_reason' => null]);
            }

            $rule->save();
            $this->audit->record(AuditAction::AutomationRuleUpdated, $actor, $rule, ['name' => $rule->name, 'active' => $rule->is_active]);
        });

        return $rule;
    }

    public function setActive(User $actor, AutomationRule $rule, bool $active): void
    {
        $this->authorize($actor);

        if ($active) {
            $this->authorizeActions($actor, $rule->actions);
        }

        DB::transaction(function () use ($actor, $rule, $active): void {
            $rule->forceFill(['is_active' => $active] + ($active ? ['disabled_reason' => null, 'failures_in_row' => 0, 'paused_until' => null] : []))->save();
            $this->audit->record(AuditAction::AutomationRuleUpdated, $actor, $rule, ['name' => $rule->name, 'active' => $active]);
        });
    }

    public function delete(User $actor, AutomationRule $rule): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($actor, $rule): void {
            $this->audit->record(AuditAction::AutomationRuleDeleted, $actor, $rule, ['name' => $rule->name]);
            $rule->delete();
        });
    }

    /** @return list<string> the presets that can be offered now */
    public function availablePresets(): array
    {
        return array_values(array_filter(self::PRESETS, fn (string $preset): bool => $preset !== 'low_stock_mail' || $this->lowStockAvailable()));
    }

    /**
     * AR-09: the ready-made rules, switched off; the tags they need are made with them.
     *
     * @param  list<string>  $presets
     * @return int how many rules were made
     */
    public function createFromPresets(User $actor, array $presets): int
    {
        $this->authorize($actor);
        $chosen = array_values(array_intersect($this->availablePresets(), $presets));

        return DB::transaction(function () use ($actor, $chosen): int {
            foreach ($chosen as $preset) {
                $this->create($actor, $this->preset($actor, $preset) + ['is_active' => false]);
            }

            return count($chosen);
        });
    }

    /** AR-03: the event exists only while the thresholds are on (LS-01). */
    public function lowStockAvailable(): bool
    {
        return app(LowStockThreshold::class)->enabled();
    }

    /**
     * RB-08: the staff rights the actions stand for.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return list<string>
     */
    public function requiredPermissions(array $actions): array
    {
        $needed = [];

        foreach ($actions as $action) {
            $permission = match (AutomationAction::tryFrom((string) ($action['type'] ?? ''))) {
                AutomationAction::AddTag => Tag::query()->whereKey((int) ($action['tag_id'] ?? 0))->value('kind') === TagKind::Customer ? 'customers.update' : 'orders.update',
                AutomationAction::AssignManager => 'orders.update',
                AutomationAction::SendWebhook => 'webhooks.manage',
                default => null,
            };

            if ($permission !== null) {
                $needed[$permission] = $permission;
            }
        }

        return array_values($needed);
    }

    /** AR-08: the mark «автор без прав» in the list. */
    public function authorLacksRights(AutomationRule $rule): bool
    {
        $author = $rule->loadMissing('createdBy')->createdBy;

        return $author === null
            || ! $this->permissions->allowsAll($author, ['automation_rules.manage', ...$this->requiredPermissions($rule->actions)]);
    }

    /**
     * Warnings of the list: actions that would be skipped now.
     *
     * @return list<string>
     */
    public function warnings(AutomationRule $rule): array
    {
        $warnings = [];

        foreach ($rule->actions as $action) {
            $missing = match (AutomationAction::tryFrom((string) ($action['type'] ?? ''))) {
                AutomationAction::AddTag => ! app(TagFeatures::class)->enabled() ? 'tags_off' : (Tag::query()->whereKey((int) ($action['tag_id'] ?? 0))->exists() ? null : 'recipient_not_found'),
                AutomationAction::AssignManager => ! app(OrderDeskSettings::class)->manager_field_enabled ? 'manager_off'
                    : (User::query()->whereKey(($action['mode'] ?? '') === 'round_robin' ? (array) ($action['user_ids'] ?? []) : [(int) ($action['user_id'] ?? 0)])->where('is_active', true)->exists() ? null : 'recipient_not_found'),
                AutomationAction::SendWebhook => ! app(WebhookFeatures::class)->enabled() ? 'webhooks_off'
                    : (WebhookEndpoint::query()->whereKey((int) ($action['endpoint_id'] ?? 0))->where('is_active', true)->whereNull('disabled_at')->exists() ? null : 'recipient_not_found'),
                AutomationAction::NotifyTelegram => ($action['to'] ?? '') === 'staff' && ! User::query()->whereKey((int) ($action['user_id'] ?? 0))->where('is_active', true)->exists() ? 'recipient_not_found' : null,
                AutomationAction::NotifyEmail => ($action['to'] ?? '') === 'staff' && ! User::query()->whereKey((array) ($action['user_ids'] ?? []))->where('is_active', true)->exists() ? 'recipient_not_found' : null,
                null => null,
            };

            if ($missing !== null) {
                $warnings[$missing] = __('automation.codes.'.$missing);
            }
        }

        if ($rule->trigger === AutomationTrigger::LowStock && ! $this->lowStockAvailable()) {
            $warnings['thresholds_off'] = __('automation.warnings.thresholds_off');
        }

        return array_values($warnings);
    }

    /** AR-10: the event of the rule already has a notice of the shop, so staff would get both. */
    public function duplicatesShopNotice(?AutomationTrigger $trigger, ?string $stage = null): bool
    {
        $notifications = app(NotificationSettings::class);
        $warehouse = app(WarehouseSettings::class);

        return match ($trigger) {
            AutomationTrigger::OrderCreated => $notifications->notify_shop_email || $notifications->notify_shop_telegram,
            AutomationTrigger::LowStock => $warehouse->low_stock_enabled && ($warehouse->low_stock_digest_mail || $warehouse->low_stock_digest_telegram),
            AutomationTrigger::WholesaleCustomer => $stage === RuleConditions::STAGE_SUBMITTED && ($notifications->notify_wholesale_email || $notifications->notify_wholesale_telegram),
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function preset(User $actor, string $preset): array
    {
        $tag = fn (TagKind $kind, string $name, TagTone $tone): int => $this->tags->ensure($actor, $kind, $name, $tone)->id;

        return ['name' => __('automation.presets.'.$preset)] + match ($preset) {
            'new_order_chat' => [
                'trigger' => AutomationTrigger::OrderCreated->value,
                'conditions' => ['types' => [OrderType::Order->value]],
                'actions' => [['type' => 'notify_telegram', 'to' => 'chat']],
            ],
            'big_order_tag' => [
                'trigger' => AutomationTrigger::OrderTotalReached->value,
                'conditions' => ['types' => [OrderType::Order->value], 'total_from' => '50000.00'],
                'actions' => [['type' => 'add_tag', 'tag_id' => $tag(TagKind::Order, __('automation.presets.tag_big'), TagTone::Warning)]],
            ],
            'low_stock_mail' => [
                'trigger' => AutomationTrigger::LowStock->value,
                'conditions' => [],
                'actions' => [['type' => 'notify_email', 'to' => 'shop']],
            ],
            'new_wholesale_tag' => [
                'trigger' => AutomationTrigger::WholesaleCustomer->value,
                'conditions' => ['stage' => RuleConditions::STAGE_APPROVED],
                'actions' => [['type' => 'add_tag', 'tag_id' => $tag(TagKind::Customer, __('automation.presets.tag_wholesale'), TagTone::Info)]],
            ],
            default => [
                'trigger' => AutomationTrigger::OrderCreated->value,
                'conditions' => ['types' => [OrderType::Order->value]],
                // The list is for the owner to fill; the author is the first in the queue.
                'actions' => [['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$actor->id]]],
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, trigger: AutomationTrigger, conditions: array<string, mixed>, actions: list<array<string, mixed>>, is_active: bool}
     */
    private function validate(array $data, ?AutomationRule $rule): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 255) {
            $this->fail('name', __('automation.errors.name'));
        }

        $trigger = $data['trigger'] ?? null;
        $trigger = $trigger instanceof AutomationTrigger ? $trigger : AutomationTrigger::tryFrom((string) $trigger);

        if ($trigger === null) {
            $this->fail('trigger', __('automation.errors.trigger'));
        }

        if ($trigger === AutomationTrigger::LowStock && $rule?->trigger !== $trigger && ! $this->lowStockAvailable()) {
            $this->fail('trigger', __('automation.errors.thresholds_off'));
        }

        $actions = array_values((array) ($data['actions'] ?? []));

        if ($actions === [] || count($actions) > self::MAX_ACTIONS) {
            $this->fail('actions', __('automation.errors.actions', ['max' => self::MAX_ACTIONS]));
        }

        return [
            'name' => $name,
            'trigger' => $trigger,
            'conditions' => $this->conditions($trigger, (array) ($data['conditions'] ?? [])),
            'actions' => array_map(fn (mixed $action): array => $this->action($trigger, (array) $action), $actions),
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function conditions(AutomationTrigger $trigger, array $input): array
    {
        // An empty field is no condition; `has_company` false («without a company») is one.
        $input = array_filter($input, fn (mixed $value, int|string $key): bool => ! in_array($value, [null, '', []], true) && ($value !== false || $key === 'has_company'), ARRAY_FILTER_USE_BOTH);

        if (array_diff(array_keys($input), RuleConditions::keys($trigger)) !== []) {
            $this->fail('conditions', __('automation.errors.conditions'));
        }

        $values = [];

        foreach ($input as $key => $value) {
            $values[(string) $key] = match ((string) $key) {
                'types' => $this->choices($value, array_map(fn (OrderType $type): string => $type->value, OrderType::cases())),
                'channels' => $this->choices($value, array_map(fn (OrderChannel $channel): string => $channel->value, OrderChannel::cases())),
                'statuses' => $this->choices($value, array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::cases())),
                'group_ids', 'category_ids' => array_values(array_unique(array_map(intval(...), (array) $value))),
                'delivery_methods', 'payment_methods' => array_values(array_unique(array_map(fn (mixed $method): string => mb_substr((string) $method, 0, 255), (array) $value))),
                'total_from', 'total_to' => $this->amount((string) $key, $value),
                'has_company' => in_array($value, [true, 1, '1', 'yes'], true),
                'only_zero' => (bool) $value,
                default => $value === RuleConditions::STAGE_SUBMITTED ? RuleConditions::STAGE_SUBMITTED : RuleConditions::STAGE_APPROVED,
            };
        }

        if ($trigger === AutomationTrigger::OrderStatusChanged && ($values['statuses'] ?? []) === []) {
            $this->fail('conditions.statuses', __('automation.errors.statuses'));
        }

        if ($trigger === AutomationTrigger::OrderTotalReached && Money::fromRubles((string) ($values['total_from'] ?? '0')) <= 0) {
            $this->fail('conditions.total_from', __('automation.errors.total_required'));
        }

        if (isset($values['total_from'], $values['total_to']) && Money::fromRubles($values['total_to']) < Money::fromRubles($values['total_from'])) {
            $this->fail('conditions.total_to', __('automation.errors.total_order'));
        }

        if ($trigger === AutomationTrigger::WholesaleCustomer) {
            $values['stage'] ??= RuleConditions::STAGE_APPROVED;
        }

        return $values;
    }

    /**
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function choices(mixed $value, array $allowed): array
    {
        $chosen = array_values(array_unique(array_map(fn (mixed $item): string => $item instanceof \BackedEnum ? (string) $item->value : (string) $item, (array) $value)));

        if (array_diff($chosen, $allowed) !== []) {
            $this->fail('conditions', __('automation.errors.conditions'));
        }

        return $chosen;
    }

    private function amount(string $key, mixed $value): string
    {
        $text = trim((string) $value);

        if (preg_match(self::AMOUNT, $text) !== 1) {
            $this->fail('conditions.'.$key, __('automation.errors.amount'));
        }

        return Money::toRubles(Money::fromRubles(str_replace(',', '.', $text)));
    }

    /**
     * The fixed keys of an action; anything else (an outside address among them) is refused.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function action(AutomationTrigger $trigger, array $input): array
    {
        $type = AutomationAction::tryFrom((string) ($input['type'] ?? ''));

        if ($type === null) {
            $this->fail('actions', __('automation.errors.action'));
        }

        $keys = match ($type) {
            AutomationAction::NotifyTelegram => ['to', 'user_id', 'text'],
            AutomationAction::NotifyEmail => ['to', 'user_ids', 'text'],
            AutomationAction::AddTag => ['tag_id'],
            AutomationAction::AssignManager => ['mode', 'user_id', 'user_ids', 'replace'],
            AutomationAction::SendWebhook => ['endpoint_id'],
        };
        $input = array_filter($input, fn (mixed $value): bool => ! in_array($value, [null, '', []], true));

        if (array_diff(array_keys($input), ['type', ...$keys]) !== []) {
            $this->fail('actions', __('automation.errors.action_field'));
        }

        $action = ['type' => $type->value];

        switch ($type) {
            case AutomationAction::NotifyTelegram:
                $action['to'] = $this->target($input, ['chat', 'staff']);

                if ($action['to'] === 'staff') {
                    $action['user_id'] = $this->staff([$input['user_id'] ?? 0], 1)[0];
                } elseif (isset($input['user_id'])) {
                    $this->fail('actions', __('automation.errors.action_field'));
                }

                break;
            case AutomationAction::NotifyEmail:
                $action['to'] = $this->target($input, ['shop', 'staff']);

                if ($action['to'] === 'staff') {
                    $action['user_ids'] = $this->staff((array) ($input['user_ids'] ?? []), self::MAX_STAFF_EMAILS);
                } elseif (isset($input['user_ids'])) {
                    $this->fail('actions', __('automation.errors.action_field'));
                }

                break;
            case AutomationAction::AddTag:
                $tag = Tag::query()->find((int) ($input['tag_id'] ?? 0));
                $allowed = match ($trigger) {
                    AutomationTrigger::LowStock => null,
                    AutomationTrigger::WholesaleCustomer => TagKind::Customer,
                    default => $tag?->kind,
                };

                if ($tag === null || $tag->kind !== $allowed) {
                    $this->fail('actions', __('automation.errors.tag'));
                }

                $action['tag_id'] = $tag->id;

                break;
            case AutomationAction::AssignManager:
                $this->onlyFor($trigger, [AutomationTrigger::OrderCreated, AutomationTrigger::OrderStatusChanged, AutomationTrigger::OrderTotalReached]);
                $action['mode'] = ($input['mode'] ?? 'user') === 'round_robin' ? 'round_robin' : 'user';

                if ($action['mode'] === 'round_robin') {
                    $action['user_ids'] = $this->staff((array) ($input['user_ids'] ?? []), self::MAX_TURNS);
                } else {
                    $action['user_id'] = $this->staff([$input['user_id'] ?? 0], 1)[0];
                }

                $action['replace'] = (bool) ($input['replace'] ?? false);

                break;
            case AutomationAction::SendWebhook:
                $this->onlyFor($trigger, [AutomationTrigger::OrderCreated, AutomationTrigger::OrderStatusChanged, AutomationTrigger::OrderTotalReached, AutomationTrigger::LowStock]);

                if (! WebhookEndpoint::query()->whereKey((int) ($input['endpoint_id'] ?? 0))->exists()) {
                    $this->fail('actions', __('automation.errors.endpoint'));
                }

                $action['endpoint_id'] = (int) $input['endpoint_id'];

                break;
        }

        if (in_array($type, [AutomationAction::NotifyTelegram, AutomationAction::NotifyEmail], true) && isset($input['text'])) {
            $action['text'] = $this->text((string) $input['text']);
        }

        return $action;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $allowed
     */
    private function target(array $input, array $allowed): string
    {
        $to = (string) ($input['to'] ?? '');

        if (! in_array($to, $allowed, true)) {
            $this->fail('actions', __('automation.errors.recipient'));
        }

        return $to;
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return non-empty-list<int> existing staff members, in the given order
     */
    private function staff(array $ids, int $max): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if ($ids === [] || count($ids) > $max || User::query()->whereKey($ids)->count() !== count($ids)) {
            $this->fail('actions', __('automation.errors.staff', ['max' => $max]));
        }

        return $ids;
    }

    private function text(string $text): string
    {
        $text = trim($text);
        preg_match_all('/\{([A-Za-z_]+)\}/', $text, $matches);

        if (mb_strlen($text) > self::MAX_TEXT || array_diff($matches[1], AutomationNotices::VARIABLES) !== []) {
            $this->fail('actions', __('automation.errors.text', ['max' => self::MAX_TEXT, 'variables' => '{'.implode('}, {', AutomationNotices::VARIABLES).'}']));
        }

        return $text;
    }

    /**
     * @param  list<AutomationTrigger>  $triggers
     */
    private function onlyFor(AutomationTrigger $trigger, array $triggers): void
    {
        if (! in_array($trigger, $triggers, true)) {
            $this->fail('actions', __('automation.errors.action_trigger'));
        }
    }

    private function authorize(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'automation_rules.manage')) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $actions
     */
    private function authorizeActions(User $actor, array $actions): void
    {
        foreach ($this->requiredPermissions($actions) as $permission) {
            if (! $this->permissions->allows($actor, $permission)) {
                $this->fail('actions', __('automation.errors.rights', ['right' => $permission]));
            }
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(['data.'.$field => $message]);
    }
}
