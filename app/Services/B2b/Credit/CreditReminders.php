<?php

declare(strict_types=1);

namespace App\Services\B2b\Credit;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Enums\OrderStatus;
use App\Jobs\SendCreditDigest;
use App\Jobs\SendCreditReminder;
use App\Models\CompanyMember;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Notifications\JobFanOut;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Pricing\ContractPrices;
use App\Settings\B2bSettings;
use App\Settings\NotificationSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * CR-06, NF-175: the daily steps of `shop:b2b`: one reminder `credit_remind_before_days` before the due date and one on
 * the day it becomes overdue, per order; and the digest of overdue payments for the shop. Only queues jobs, in batches
 * of 200; nothing but the settings is read while the feature or its switch is off.
 */
final class CreditReminders
{
    public const BATCH = 200;

    public const BEFORE = 'before';

    public const OVERDUE = 'overdue';

    public function __construct(private readonly CreditService $credit) {}

    /**
     * @return int orders marked as reminded
     */
    public function remind(): int
    {
        $settings = app(B2bSettings::class);

        if (! $settings->credit_reminders || ! $this->credit->enabled()) {
            return 0;
        }

        $today = ContractPrices::today();
        $past = CarbonImmutable::parse($today)->addDays($settings->credit_remind_before_days + 1)->toDateString();

        return $this->claim(self::BEFORE, 'credit_reminded_at', fn (Builder $q) => $q->where('payment_due_at', '>=', $today)->where('payment_due_at', '<', $past))
            + $this->claim(self::OVERDUE, 'credit_overdue_notified_at', fn (Builder $q) => $q->where('payment_due_at', '<', $today));
    }

    /**
     * @return int messages queued
     */
    public function digest(): int
    {
        if (! app(B2bSettings::class)->credit_staff_digest || ! $this->credit->enabled()) {
            return 0;
        }

        $row = CreditDebt::overdue(DB::table('orders')->whereNull('orders.deleted_at'))
            ->selectRaw('COUNT(*) AS overdue_count, COALESCE(SUM('.CreditDebt::DUE.'), 0) AS overdue_sum')->first();
        $count = (int) ($row->overdue_count ?? 0);

        // A second run of the same day sends nothing.
        if ($count === 0 || ! Cache::add('credit-digest:'.ContractPrices::today(), true, now()->addDays(2))) {
            return 0;
        }

        $params = ['count' => (string) $count, 'amount' => Money::format((int) round((float) ($row->overdue_sum ?? 0)))];
        $notifications = app(NotificationSettings::class);
        /** @var list<ShouldQueue> $jobs */
        $jobs = [];

        foreach ($notifications->notify_shop_email ? array_values(array_unique(array_filter($notifications->notify_emails))) : [] as $email) {
            $jobs[] = new SendCreditDigest(SendCreditDigest::MAIL, $email, $params);
        }

        if ($notifications->notify_shop_telegram && app(TelegramNotifier::class)->isEnabled()) {
            $jobs[] = new SendCreditDigest(SendCreditDigest::TELEGRAM, null, $params);
        }

        JobFanOut::dispatch($jobs);

        return count($jobs);
    }

    /**
     * @param  callable(Builder<Order>): mixed  $window
     */
    private function claim(string $kind, string $mark, callable $window): int
    {
        $query = CreditDebt::unpaid(Order::query()->whereNotNull('credit_account_id')->where('status', '!=', OrderStatus::Cancelled->value)->whereNull($mark));
        $window($query);
        $claimed = 0;

        $query->select(['id', 'customer_id', 'customer_company_id'])->chunkById(self::BATCH, function (Collection $orders) use ($kind, $mark, &$claimed): void {
            $managers = $this->managers($orders);

            foreach ($orders as $order) {
                $recipients = array_values(array_unique(array_filter([
                    $order->customer_id,
                    ...($order->customer_company_id === null ? [] : ($managers[$order->customer_company_id] ?? [])),
                ])));

                // The mark and the jobs are one transaction, so a reminder is neither lost nor sent twice.
                $claimed += DB::transaction(function () use ($order, $kind, $mark, $recipients): int {
                    $done = Order::query()->whereKey($order->id)->whereNull($mark)->update([$mark => now()]);

                    if ($done === 1) {
                        JobFanOut::dispatch(array_map(fn (int $customerId): SendCreditReminder => new SendCreditReminder($order->id, $customerId, $kind), $recipients));
                    }

                    return $done;
                });
            }
        });

        return $claimed;
    }

    /**
     * CR-06: of an order of a company the managers are told too.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, list<int>>
     */
    private function managers(Collection $orders): array
    {
        $companies = $orders->pluck('customer_company_id')->filter()->unique()->all();

        if ($companies === [] || ! app(CompanyAccess::class)->enabled()) {
            return [];
        }

        return CompanyMember::query()->whereIn('customer_company_id', $companies)->where('role', CompanyRole::Owner->value)
            ->where('status', CompanyMemberStatus::Active->value)->whereNotNull('customer_id')->orderBy('id')
            ->get(['customer_company_id', 'customer_id'])->groupBy('customer_company_id')
            ->map(fn (Collection $rows): array => array_values($rows->pluck('customer_id')->map(intval(...))->all()))->all();
    }
}
