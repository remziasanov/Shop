<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationAction;
use App\Enums\AutomationTrigger;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\WholesaleApplications\WholesaleApplicationResource;
use App\Jobs\RunAutomationRule;
use App\Jobs\SendAutomationNotice;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WholesaleApplication;
use App\Services\Notifications\HtmlEscaper;
use App\Services\Notifications\Messages\OrderMessage;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Notifications\Templates\TemplateText;
use App\Services\Telegram\Staff\StaffAccess;
use App\Services\Users\PermissionService;
use App\Services\Variants\VariantLabel;
use App\Settings\NotificationSettings;
use App\Support\Money;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AR-04, AR-06: the notices of rules to the shop: the work chat, staff with a linked Telegram, staff e-mail and the
 * notification addresses of the shop. No outside address can be named. A notice carries the number, the sum and a link,
 * never the phone, e-mail or address of the customer. Limits: 30 messages an hour per rule; «low stock» notices are
 * collected into one message by `shop:integrations`.
 *
 * @phpstan-type Message array{title: string, lines: list<string>, url: string|null}
 */
final class AutomationNotices
{
    public const PER_HOUR = 30;

    public const DIGEST_LINES = 50;

    private const WINDOW = 3600;

    private const DIGEST_LIMIT = 1000;

    public const VARIABLES = ['number', 'total', 'status', 'group', 'sku', 'name', 'available'];

    public const UNIT_VARIABLES = ['sku', 'name', 'available'];

    public function __construct(
        private readonly TemplateText $templates,
        private readonly TelegramNotifier $telegram,
    ) {}

    /**
     * @param  array<string, mixed>  $action
     * @return array{0: string, 1: string} status and code of the action
     */
    public function send(AutomationRule $rule, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        [$channel, $recipients, $problem] = $this->recipients($action, $subject instanceof Order);

        if ($recipients === []) {
            return [RuleActions::SKIPPED, $problem];
        }

        [$admitted, $more] = $this->admit($rule->id);

        if ($more > 0) {
            $this->summary($rule, $more);
        }

        if (! $admitted) {
            return [RuleActions::SKIPPED, 'limited'];
        }

        $this->dispatch($channel, $recipients, $this->message($rule, $action, $subject), $subject instanceof Order);

        return [RuleActions::DONE, 'queued'];
    }

    /**
     * «Ещё N срабатываний» of the windows that ended (shop:integrations).
     */
    public function flushLimits(): int
    {
        $sent = 0;

        foreach (AutomationRule::query()->get() as $rule) {
            $more = $this->takeMore($rule->id);

            if ($more > 0) {
                $this->summary($rule, $more);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * AR-06: one message per «notify» action of a rule with the units collected since the last round.
     *
     * @return int how many messages were queued
     */
    public function flushLowStock(float $deadline): int
    {
        $pending = AutomationRun::query()
            ->where('event', AutomationTrigger::LowStock->value)
            ->where('created_at', '>=', now()->subDays(2))
            ->where('results', 'like', '%"pending"%')
            ->orderBy('id')
            ->limit(self::DIGEST_LIMIT)
            ->get(['id', 'automation_rule_id'])
            ->groupBy('automation_rule_id');
        $sent = 0;

        foreach ($pending as $ruleId => $rows) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $rule = AutomationRule::query()->find($ruleId);

            if ($rule !== null) {
                $sent += DB::transaction(fn (): int => $this->digest($rule, array_values($rows->modelKeys())), 3);
            }
        }

        return $sent;
    }

    /**
     * AR-06: a paused rule, told once to the owner: the shop notices that are switched on, and always the bell of the
     * admin panel for the staff who manage rules.
     */
    public function paused(AutomationRule $rule, int $cap): void
    {
        try {
            $settings = app(NotificationSettings::class);
            $message = [
                'title' => __('automation.notice.paused_title', ['name' => $rule->name]),
                'lines' => [__('automation.notice.paused', ['cap' => $cap])],
                'url' => null,
            ];

            if ($settings->notify_shop_email) {
                $this->dispatch(SendAutomationNotice::MAIL, array_values(array_unique(array_filter($settings->notify_emails))), $message, false);
            }

            if ($settings->notify_shop_telegram && $this->telegram->isEnabled()) {
                $this->dispatch(SendAutomationNotice::CHAT, [null], $message, false);
            }
        } catch (Throwable $e) {
            report($e);
        }

        $this->bell($rule->name, $cap);
    }

    /** After the commit, as the pause itself: a rolled back pause tells nobody. */
    private function bell(string $name, int $cap): void
    {
        DB::afterCommit(static function () use ($name, $cap): void {
            try {
                $permissions = app(PermissionService::class);
                $staff = User::query()->where('is_active', true)->limit(200)->get()
                    ->filter(fn (User $user): bool => $permissions->allows($user, 'automation_rules.manage'));

                if ($staff->isNotEmpty()) {
                    Notification::make()->warning()
                        ->title(__('automation.notice.paused_title', ['name' => $name]))
                        ->body(__('automation.notice.paused', ['cap' => $cap]))
                        ->sendToDatabase($staff);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @param  list<int>  $runIds
     */
    private function digest(AutomationRule $rule, array $runIds): int
    {
        $runs = AutomationRun::query()->whereKey($runIds)->lockForUpdate()->get();
        $byAction = [];
        $changed = [];

        foreach ($runs as $run) {
            $results = $run->results ?? [];

            foreach ($results as $position => $row) {
                if (is_array($row) && ($row['code'] ?? null) === 'pending') {
                    $byAction[$position][] = $run;
                    $results[$position]['code'] = 'queued';
                    $changed[$run->id] = $results;
                }
            }
        }

        $actions = $rule->actions;
        $sent = 0;

        foreach ($byAction as $position => $list) {
            $action = $actions[$position] ?? null;

            if ($action === null) {
                continue;
            }

            [$channel, $recipients, $problem] = $this->recipients($action, false);

            if ($recipients === []) {
                foreach ($list as $run) {
                    $changed[$run->id][$position] = RuleActions::outcome((string) $action['type'], RuleActions::SKIPPED, $problem);
                }

                continue;
            }

            $message = $this->lowStockMessage($rule, $action, $list);

            if ($message !== null) {
                $this->dispatch($channel, $recipients, $message, false);
                $sent++;
            }
        }

        foreach ($changed as $id => $results) {
            AutomationRun::query()->whereKey($id)->update(['results' => json_encode($results)]);
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  list<AutomationRun>  $runs
     * @return Message|null
     */
    private function lowStockMessage(AutomationRule $rule, array $action, array $runs): ?array
    {
        $ids = [RunAutomationRule::PRODUCT => [], RunAutomationRule::VARIANT => []];

        foreach ($runs as $run) {
            $ids[$run->subject_type][$run->subject_id] = $run->subject_id;
        }

        $units = [];

        foreach (Product::query()->whereKey(array_values($ids[RunAutomationRule::PRODUCT]))->orderBy('name')->get() as $product) {
            $units[] = [$product, $product->name];
        }

        $variants = ProductVariant::query()->with('product')->whereKey(array_values($ids[RunAutomationRule::VARIANT]))->orderBy('sku')->get();
        $labels = $variants->isEmpty() ? [] : app(VariantLabel::class)->forMany($variants->all());

        foreach ($variants as $variant) {
            $label = $labels[$variant->id] ?? '';
            $units[] = [$variant, $variant->stockProduct()->name.($label === '' ? '' : ' ('.$label.')')];
        }

        if ($units === []) {
            return null;
        }

        $text = (string) ($action['text'] ?? '');
        $perUnit = array_intersect($this->templates->variablesIn($text), self::UNIT_VARIABLES) !== [];
        $lines = [];

        foreach (array_slice($units, 0, self::DIGEST_LINES) as [$unit, $name]) {
            $values = ['sku' => (string) $unit->sku, 'name' => $name, 'available' => (string) max((int) $unit->stock_qty - (int) $unit->reserved_qty, 0)];
            $line = __('automation.notice.unit', $values);
            $lines[] = $perUnit ? $line.' — '.$this->templates->values($text, $values, self::VARIABLES) : $line;
        }

        if (count($units) > self::DIGEST_LINES) {
            $lines[] = __('automation.notice.more', ['count' => count($units) - self::DIGEST_LINES]);
        }

        if ($text !== '' && ! $perUnit) {
            $lines[] = $this->templates->values($text, [], self::VARIABLES);
        }

        return [
            'title' => __('automation.notice.title', ['name' => $rule->name]),
            'lines' => [__('automation.notice.low_stock'), ...$lines],
            'url' => ProductResource::getUrl('index', ['filters' => ['stock' => ['value' => 'reorder']]], panel: 'admin'),
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return Message
     */
    private function message(AutomationRule $rule, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        $values = [];
        $url = null;
        $line = '';

        if ($subject instanceof Order) {
            $values = [
                'number' => $subject->number,
                'total' => Money::format(Money::fromRubles((string) $subject->total)),
                'status' => $subject->status->label($subject->type),
                'group' => (string) $subject->customer_group_name,
            ];
            $line = __('automation.notice.'.$rule->trigger->value, $values + ['type' => $subject->type->label()]);
            $url = OrderMessage::adminUrl($subject);
        } elseif ($subject instanceof WholesaleApplication) {
            $stage = $rule->conditions['stage'] ?? RuleConditions::STAGE_APPROVED;
            $values = ['number' => (string) $subject->id, 'group' => (string) $subject->decidedGroup?->name];
            $line = __('automation.notice.wholesale_'.$stage, $values);
            $url = WholesaleApplicationResource::getUrl('view', ['record' => $subject], panel: 'admin');
        }

        $lines = [$line];
        $text = (string) ($action['text'] ?? '');

        if ($text !== '') {
            $lines[] = $this->templates->values($text, $values, self::VARIABLES);
        }

        return ['title' => __('automation.notice.title', ['name' => $rule->name]), 'lines' => $lines, 'url' => $url];
    }

    private function summary(AutomationRule $rule, int $more): void
    {
        $message = [
            'title' => __('automation.notice.title', ['name' => $rule->name]),
            'lines' => [__('automation.notice.limited', ['count' => $more])],
            'url' => null,
        ];

        foreach ($rule->actions as $action) {
            if (in_array($action['type'] ?? null, [AutomationAction::NotifyTelegram->value, AutomationAction::NotifyEmail->value], true)) {
                [$channel, $recipients] = $this->recipients($action, false);
                $this->dispatch($channel, $recipients, $message, false);
            }
        }
    }

    /**
     * Who a «notify» action writes to now.
     *
     * @param  array<string, mixed>  $action
     * @return array{0: string, 1: list<int|string|null>, 2: string} channel, recipients and why there are none
     */
    private function recipients(array $action, bool $aboutOrder): array
    {
        $to = (string) ($action['to'] ?? '');

        if ($action['type'] === AutomationAction::NotifyEmail->value) {
            $emails = $to === 'shop'
                ? array_filter(app(NotificationSettings::class)->notify_emails)
                : $this->staffEmails((array) ($action['user_ids'] ?? []), $aboutOrder);

            return [SendAutomationNotice::MAIL, array_values(array_unique($emails)), 'recipient_not_found'];
        }

        if ($to === 'chat') {
            return [SendAutomationNotice::CHAT, $this->telegram->isEnabled() ? [null] : [], 'telegram_off'];
        }

        if (! app(StaffAccess::class)->botReady()) {
            return [SendAutomationNotice::STAFF, [], 'telegram_off'];
        }

        $user = User::query()->find((int) ($action['user_id'] ?? 0));

        return [SendAutomationNotice::STAFF, $user !== null && SendAutomationNotice::account($user, $aboutOrder) !== null ? [$user->id] : [], 'recipient_not_found'];
    }

    /**
     * A letter about a request goes only to staff who may see requests, as the personal Telegram message does (TF-13).
     *
     * @param  array<array-key, mixed>  $ids
     * @return list<string>
     */
    private function staffEmails(array $ids, bool $aboutOrder): array
    {
        $users = User::query()->whereKey($ids)->where('is_active', true)->get();

        if ($aboutOrder) {
            $permissions = app(PermissionService::class);
            $users = $users->filter(fn (User $user): bool => $permissions->allows($user, 'orders.view'));
        }

        return array_values($users->map(fn (User $user): string => (string) $user->email)->all());
    }

    /**
     * @param  list<int|string|null>  $recipients
     * @param  Message  $message
     */
    private function dispatch(string $channel, array $recipients, array $message, bool $aboutOrder): void
    {
        foreach ($recipients as $recipient) {
            SendAutomationNotice::dispatch(
                $channel,
                $recipient === null ? null : (string) $recipient,
                $message['title'],
                $channel === SendAutomationNotice::MAIL ? '' : self::html($message),
                $message['lines'],
                $message['url'],
                $aboutOrder,
            );
        }
    }

    /**
     * @param  Message  $message
     */
    private static function html(array $message): string
    {
        $parts = ['<b>'.HtmlEscaper::e($message['title']).'</b>', ...array_map(HtmlEscaper::e(...), $message['lines'])];

        if ($message['url'] !== null) {
            $parts[] = '<a href="'.HtmlEscaper::e($message['url']).'">'.HtmlEscaper::e(__('automation.notice.open')).'</a>';
        }

        return implode("\n", $parts);
    }

    /**
     * @return array{0: bool, 1: int} whether a message may go, and how many were held back in the window that ended
     */
    private function admit(int $ruleId): array
    {
        return $this->locked($ruleId, function (array $state): array {
            $more = 0;

            if (now()->getTimestamp() >= $state['from'] + self::WINDOW) {
                $more = $state['more'];
                $state = ['from' => now()->getTimestamp(), 'sent' => 0, 'more' => 0];
            }

            $admitted = $state['sent'] < self::PER_HOUR;
            $state[$admitted ? 'sent' : 'more']++;

            return [$state, [$admitted, $more]];
        });
    }

    private function takeMore(int $ruleId): int
    {
        return $this->locked($ruleId, function (array $state): array {
            if ($state['more'] === 0 || now()->getTimestamp() < $state['from'] + self::WINDOW) {
                return [$state, 0];
            }

            return [['from' => 0, 'sent' => 0, 'more' => 0], $state['more']];
        });
    }

    /**
     * @template T
     *
     * @param  callable(array{from: int, sent: int, more: int}): array{0: array{from: int, sent: int, more: int}, 1: T}  $work
     * @return T
     */
    private function locked(int $ruleId, callable $work): mixed
    {
        $key = 'automation.notices.'.$ruleId;

        return Cache::lock($key.'.lock', 10)->block(5, function () use ($key, $work): mixed {
            [$state, $result] = $work(Cache::get($key, ['from' => 0, 'sent' => 0, 'more' => 0]));
            Cache::put($key, $state, now()->addDay());

            return $result;
        });
    }
}
