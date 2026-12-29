<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationAction;
use App\Enums\AutomationTrigger;
use App\Enums\OrderChangeKind;
use App\Enums\TagKind;
use App\Enums\WebhookEvent;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tag;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WholesaleApplication;
use App\Services\Integrations\Webhooks\OrderWebhooks;
use App\Services\Integrations\Webhooks\StockWebhooks;
use App\Services\Integrations\Webhooks\WebhookFeatures;
use App\Services\Integrations\Webhooks\WebhookOutbox;
use App\Services\Orders\OrderService;
use App\Services\Tags\TagFeatures;
use App\Services\Tags\Tags;
use App\Settings\OrderDeskSettings;

/**
 * AR-04: the actions of a rule, the whole list. None of them speaks to a customer or changes a status. Each returns a
 * result of codes only, without texts or customer data (NF-178). Runs inside the transaction of {@see RuleRunner}.
 */
final class RuleActions
{
    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    /** Codes of skipped actions that the owner should look at (the run is then «частично»). */
    public const PROBLEMS = ['recipient_not_found', 'tags_off', 'manager_off', 'webhooks_off', 'telegram_off', 'queue_full'];

    public function __construct(
        private readonly Tags $tags,
        private readonly AutomationNotices $notices,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function outcome(string $action, string $status, string $code): array
    {
        return ['action' => $action, 'status' => $status, 'code' => $code];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    public function execute(AutomationRule $rule, AutomationRun $run, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        $type = AutomationAction::from((string) $action['type']);
        $outcome = match ($type) {
            AutomationAction::NotifyTelegram, AutomationAction::NotifyEmail => $this->notify($rule, $action, $subject),
            AutomationAction::AddTag => $this->addTag($rule, $action, $subject),
            AutomationAction::AssignManager => $this->assignManager($rule, $action, $subject),
            AutomationAction::SendWebhook => $this->sendWebhook($rule, $action, $subject),
        };

        if ($subject instanceof Order && $outcome['status'] === self::DONE) {
            $this->history($rule, $run, $subject, $outcome);
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function notify(AutomationRule $rule, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        $type = (string) $action['type'];

        // AR-06: «low stock» notices are collected into one message by shop:integrations.
        if ($rule->trigger === AutomationTrigger::LowStock) {
            return self::outcome($type, self::DONE, 'pending');
        }

        [$status, $code] = $this->notices->send($rule, $action, $subject);

        return self::outcome($type, $status, $code);
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function addTag(AutomationRule $rule, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        $type = AutomationAction::AddTag->value;

        if (! app(TagFeatures::class)->enabled()) {
            return self::outcome($type, self::SKIPPED, 'tags_off');
        }

        $tag = Tag::query()->find((int) ($action['tag_id'] ?? 0));

        if ($tag === null) {
            return self::outcome($type, self::SKIPPED, 'recipient_not_found');
        }

        $target = match (true) {
            $tag->kind === TagKind::Order => $subject instanceof Order ? $subject : null,
            $subject instanceof Order, $subject instanceof WholesaleApplication => Customer::query()->whereKey($subject->customer_id)->whereNull('anonymized_at')->first(),
            default => null,
        };

        if ($target === null) {
            return self::outcome($type, self::SKIPPED, 'no_customer');
        }

        $added = $this->tags->putByRule($target, $tag, $rule->id);

        return self::outcome($type, $added ? self::DONE : self::SKIPPED, $added ? 'tag_added' : 'already_tagged') + ['tag_id' => $tag->id];
    }

    /**
     * AR-04: a set staff member or «по очереди» under the lock of the rule row.
     *
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function assignManager(AutomationRule $rule, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        $type = AutomationAction::AssignManager->value;

        if (! $subject instanceof Order) {
            return self::outcome($type, self::SKIPPED, 'recipient_not_found');
        }

        if (! app(OrderDeskSettings::class)->manager_field_enabled) {
            return self::outcome($type, self::SKIPPED, 'manager_off');
        }

        $locked = AutomationRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
        $turns = ($action['mode'] ?? 'user') === 'round_robin';
        $list = array_map(intval(...), $turns ? (array) ($action['user_ids'] ?? []) : [$action['user_id'] ?? 0]);
        $active = User::query()->whereKey($list)->where('is_active', true)->get()->keyBy('id');
        $manager = null;

        if ($turns) {
            $last = array_search($locked->round_robin_cursor, $list, true);
            $start = $last === false ? 0 : $last + 1;

            for ($i = 0; $i < count($list) && $manager === null; $i++) {
                $manager = $active->get($list[($start + $i) % count($list)]);
            }
        } else {
            $manager = $active->get($list[0]);
        }

        if ($manager === null) {
            return self::outcome($type, self::SKIPPED, 'recipient_not_found');
        }

        $result = app(OrderService::class)->assignManagerByRule($subject->id, $manager, (bool) ($action['replace'] ?? false));

        if ($result !== 'assigned') {
            return self::outcome($type, self::SKIPPED, $result);
        }

        if ($turns) {
            $locked->forceFill(['round_robin_cursor' => $manager->id])->saveQuietly();
        }

        return self::outcome($type, self::DONE, 'manager_assigned') + ['user_id' => $manager->id];
    }

    /**
     * WH-03 `automation.fired`: the name of the rule with the request or the unit.
     *
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function sendWebhook(AutomationRule $rule, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        $type = AutomationAction::SendWebhook->value;

        if (! app(WebhookFeatures::class)->enabled()) {
            return self::outcome($type, self::SKIPPED, 'webhooks_off');
        }

        $endpoint = WebhookEndpoint::query()->whereKey((int) ($action['endpoint_id'] ?? 0))->where('is_active', true)->whereNull('disabled_at')->first();

        if ($endpoint === null || $subject instanceof WholesaleApplication) {
            return self::outcome($type, self::SKIPPED, 'recipient_not_found');
        }

        $outbox = app(WebhookOutbox::class);

        if ($outbox->overflowed($endpoint->id)) {
            return self::outcome($type, self::SKIPPED, 'queue_full');
        }

        // A fresh copy: the earlier actions of the run changed the request (version, updated_at, manager, tags).
        $data = $subject instanceof Order
            ? ['rule' => $rule->name] + app(OrderWebhooks::class)->data($subject->fresh() ?? $subject, $endpoint->with_contacts)
            : ['rule' => $rule->name, 'item' => StockWebhooks::item((string) $subject->sku, $subject->stock_qty, (int) $subject->reserved_qty)];

        $outbox->add($endpoint->id, WebhookEvent::AutomationFired, $data, $subject instanceof Order ? $subject->id : null);

        return self::outcome($type, self::DONE, 'webhook_queued') + ['endpoint_id' => $endpoint->id];
    }

    /**
     * AR-07: «Правило „…“: …» in the history of the request.
     *
     * @param  array<string, mixed>  $outcome
     */
    private function history(AutomationRule $rule, AutomationRun $run, Order $order, array $outcome): void
    {
        $text = match ($outcome['code']) {
            'tag_added' => __('automation.history.tag_added', ['tag' => Tag::query()->whereKey($outcome['tag_id'])->value('name')]),
            'manager_assigned' => __('automation.history.manager_assigned', ['name' => User::query()->whereKey($outcome['user_id'])->value('name')]),
            'webhook_queued' => __('automation.history.webhook'),
            'queued' => __('automation.history.'.$outcome['action']),
            default => null,
        };

        if ($text === null) {
            return;
        }

        OrderChange::query()->create([
            'order_id' => $order->id,
            // One entry of the history per run.
            'batch_uuid' => sprintf('00000000-0000-4000-8000-%012d', $run->id),
            'kind' => OrderChangeKind::Rule,
            'field' => 'automation',
            'order_item_id' => null,
            'item_label' => mb_substr($rule->name, 0, 600),
            'old_value' => null,
            'new_value' => $text,
            'user_id' => null,
            'created_at' => now(),
        ]);
    }

    /**
     * The line of «Проверить на заказе»: what the action would do now.
     *
     * @param  array<string, mixed>  $action
     */
    public function describe(array $action, Order $order): string
    {
        $type = AutomationAction::from((string) $action['type']);
        $line = __('automation.actions.'.$type->value);

        if ($type === AutomationAction::AddTag) {
            $line .= ' «'.(Tag::query()->whereKey((int) ($action['tag_id'] ?? 0))->value('name') ?? __('automation.codes.recipient_not_found')).'»';
        }

        if ($type === AutomationAction::AssignManager && $order->manager_id !== null && ! ($action['replace'] ?? false)) {
            $line .= ' — '.__('automation.codes.already_set');
        }

        return $line;
    }
}
