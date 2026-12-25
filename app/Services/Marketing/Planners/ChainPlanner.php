<?php

declare(strict_types=1);

namespace App\Services\Marketing\Planners;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\ReturnState;
use App\Enums\TriggerChain;
use App\Models\Customer;
use App\Services\Catalog\CategoryTree;
use App\Services\Marketing\ChainOptions;
use App\Services\Marketing\ChainState;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\FrequencyCap;
use App\Services\Marketing\MarketingEligibility;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\MarketingOutbox;
use App\Services\Segments\CountedOrders;
use App\Settings\ReengagementSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * TC-02…TC-07: up to 200 candidates of one chain per run, within the daily limit of all chains and the frequency cap.
 * The outbox row itself marks a candidate as planned; a candidate who may not be written to gets no row and is looked at
 * again.
 *
 * @phpstan-type Candidate array{key: int, customer_id: int, subject_id: int|null, dedupe: string, consent_by: CarbonInterface|null}
 */
final class ChainPlanner
{
    public const BATCH = 200;

    /** TC-04: one «repeat» message per customer in this many days. */
    public const REPEAT_INTERVAL_DAYS = 30;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly MarketingEligibility $eligibility,
        private readonly FrequencyCap $cap,
        private readonly MarketingOutbox $outbox,
        private readonly PlanningLock $lock,
        private readonly ChainState $state,
        private readonly CategoryTree $tree,
    ) {}

    /** @return int customers queued */
    public function run(TriggerChain $chain, float $deadline): int
    {
        $kind = $this->kind($chain);

        if (! $this->features->isEnabled($kind)) {
            return 0;
        }

        $options = ChainOptions::for($chain);

        if ($options->channels === []) {
            return 0;
        }

        $enabledAt = $this->state->enabledAt($chain);
        $planned = 0;
        $last = 0;

        do {
            [$count, $seen, $last, $room] = $this->lock->run(fn (): array => $this->batch($chain, $options, $enabledAt, $last, self::BATCH - $planned));
            $planned += $count;
        } while ($seen === self::BATCH && $room && $planned < self::BATCH && microtime(true) < $deadline);

        return $planned;
    }

    private function kind(TriggerChain $chain): MarketingMessageKind
    {
        return match ($chain) {
            TriggerChain::Welcome => MarketingMessageKind::ChainWelcome,
            TriggerChain::Winback => MarketingMessageKind::ChainWinback,
            TriggerChain::Repeat => MarketingMessageKind::ChainRepeat,
        };
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: bool} customers queued, candidates read, last key read, daily room left
     */
    private function batch(TriggerChain $chain, ChainOptions $options, CarbonImmutable $enabledAt, int $last, int $limit): array
    {
        // TC-07: the daily limit counts rows, across the three chains and both channels.
        $room = app(ReengagementSettings::class)->chains_per_day - DB::table('marketing_messages')
            ->whereIn('kind', [MarketingMessageKind::ChainWelcome->value, MarketingMessageKind::ChainWinback->value, MarketingMessageKind::ChainRepeat->value])
            ->where('created_at', '>=', now()->startOfDay())
            ->where('status', '!=', MarketingMessageStatus::Cancelled->value)
            ->count();

        if ($room <= 0) {
            return [0, 0, $last, false];
        }

        $candidates = $this->candidates($chain, $options, $enabledAt, $last);

        if ($candidates === []) {
            return [0, 0, $last, true];
        }

        $ids = array_column($candidates, 'customer_id');
        $blocked = array_flip($this->cap->blocked($ids));
        $customers = Customer::query()->with('telegramAccount')->whereKey($ids)->get()->keyBy('id');
        $rows = [];
        $done = [];

        foreach ($candidates as $candidate) {
            $customer = $customers->get($candidate['customer_id']);
            $last = $candidate['key'];

            if (count($done) >= $limit || $room <= 0 || $customer === null || isset($blocked[$customer->id]) || isset($done[$customer->id])) {
                continue;
            }

            foreach ($options->channels as $channel) {
                if ($room <= 0 || $this->eligibility->check($customer, $channel) !== null || $this->consentTooLate($customer, $channel, $candidate['consent_by'])) {
                    continue;
                }

                $rows[] = [
                    'kind' => $this->kind($chain),
                    'channel' => $channel,
                    'customer_id' => $customer->id,
                    'subject_type' => $candidate['subject_id'] === null ? null : 'order',
                    'subject_id' => $candidate['subject_id'],
                    'dedupe_key' => $candidate['dedupe'].':'.$channel->value,
                ];
                $done[$customer->id] = true;
                $room--;
            }
        }

        $this->outbox->enqueueMany($rows);

        return [count($done), count($candidates), $last, $room > 0];
    }

    /** TC-02: consent given after the moment of the welcome does not start it. */
    private function consentTooLate(Customer $customer, MarketingChannel $channel, ?CarbonInterface $deadline): bool
    {
        $given = $customer->{ConsentService::column($channel)};

        return $deadline !== null && $given !== null && $given->gt($deadline);
    }

    /**
     * @return list<Candidate>
     */
    private function candidates(TriggerChain $chain, ChainOptions $options, CarbonImmutable $enabledAt, int $last): array
    {
        return match ($chain) {
            TriggerChain::Welcome => $this->welcome($options, $enabledAt, $last),
            TriggerChain::Winback => $this->winback($options, $last),
            TriggerChain::Repeat => $this->repeat($options, $last),
        };
    }

    /**
     * TC-02: confirmed after the chain was switched on, the delay has passed (and not more than the life of a row ago).
     *
     * @return list<Candidate>
     */
    private function welcome(ChainOptions $options, CarbonImmutable $enabledAt, int $last): array
    {
        $delay = app(ReengagementSettings::class)->welcome_delay_hours;
        $from = CarbonImmutable::now()->subHours($delay + (int) MarketingMessageKind::ChainWelcome->ttlHours());

        $query = Customer::query()->where('customers.id', '>', $last)
            ->where('customers.email_verified_at', '>=', $enabledAt->max($from))
            ->where('customers.email_verified_at', '<=', now()->subHours($delay))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('marketing_messages')
                ->whereColumn('marketing_messages.customer_id', 'customers.id')
                ->where('marketing_messages.kind', MarketingMessageKind::ChainWelcome->value));
        $this->reachable($query, $options, 'customers.id');

        return $query->orderBy('customers.id')->limit(self::BATCH)->get(['customers.id', 'customers.email_verified_at'])
            ->map(fn (Customer $customer): array => [
                'key' => $customer->id,
                'customer_id' => $customer->id,
                'subject_id' => null,
                'dedupe' => 'welcome:'.$customer->id,
                'consent_by' => $customer->email_verified_at?->copy()->addHours($delay),
            ])->values()->all();
    }

    /**
     * TC-03: the last order is between `winback_days` and `winback_max_days` old and nothing came after it.
     *
     * @return list<Candidate>
     */
    private function winback(ChainOptions $options, int $last): array
    {
        $settings = app(ReengagementSettings::class);
        $query = Customer::query()->toBase()
            ->join('customer_stats', 'customer_stats.customer_id', '=', 'customers.id')
            ->join('orders', 'orders.id', '=', 'customer_stats.last_order_id')
            ->where('customers.id', '>', $last)
            ->where('customer_stats.last_order_at', '<=', now()->subDays($settings->winback_days))
            ->where('customer_stats.last_order_at', '>=', now()->subDays($settings->winback_max_days))
            ->where('orders.return_state', '!=', ReturnState::Full->value)
            ->whereNull('orders.deleted_at')
            // Figures are up to a day old: a newer request is looked up in the requests themselves.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('orders as later')
                ->whereColumn('later.customer_id', 'customers.id')
                ->whereColumn('later.id', '>', 'customer_stats.last_order_id')
                ->whereNull('later.deleted_at'))
            // One message per pause.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('marketing_messages')
                ->whereColumn('marketing_messages.customer_id', 'customers.id')
                ->where('marketing_messages.kind', MarketingMessageKind::ChainWinback->value)
                ->whereColumn('marketing_messages.subject_id', 'customer_stats.last_order_id'));
        $this->reachable($query, $options, 'customers.id');

        return $query->orderBy('customers.id')->limit(self::BATCH)->get(['customers.id', 'customer_stats.last_order_id'])
            ->map(fn (object $row): array => [
                'key' => (int) $row->id,
                'customer_id' => (int) $row->id,
                'subject_id' => (int) $row->last_order_id,
                'dedupe' => 'winback:'.$row->id.':'.$row->last_order_id,
                'consent_by' => null,
            ])->values()->all();
    }

    /**
     * TC-04: a completed order `repeat_days` old with nothing after it, optionally with goods of the chosen categories.
     *
     * @return list<Candidate>
     */
    private function repeat(ChainOptions $options, int $last): array
    {
        $settings = app(ReengagementSettings::class);
        $categories = [];

        foreach ($settings->repeat_category_ids as $id) {
            $categories = [...$categories, (int) $id, ...$this->tree->descendantIds((int) $id)];
        }

        // D-299: not older than the term plus a week. The bound moves with the clock, so it also leaves out what was
        // completed longer ago than that before the chain was switched on (TC-04).
        $from = now()->subDays($settings->repeat_days + 7)->toDateTimeString();
        $to = now()->subDays($settings->repeat_days)->toDateTimeString();
        $query = CountedOrders::constrain(DB::table('orders'))
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('orders.id', '>', $last)
            // SG-03: the date of CountedOrders; spelled out in two branches so that rows with `completed_at` use its index.
            ->where(fn ($query) => $query
                ->whereBetween('orders.completed_at', [$from, $to])
                ->orWhere(fn ($query) => $query
                    ->whereNull('orders.completed_at')
                    ->whereRaw(CountedOrders::DATE.' between ? and ?', [$from, $to])))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('orders as later')
                ->whereColumn('later.customer_id', 'orders.customer_id')
                ->whereColumn('later.id', '>', 'orders.id')
                ->whereNull('later.deleted_at'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('marketing_messages')
                ->whereColumn('marketing_messages.customer_id', 'orders.customer_id')
                ->where('marketing_messages.kind', MarketingMessageKind::ChainRepeat->value)
                ->where(fn ($query) => $query
                    ->whereColumn('marketing_messages.subject_id', 'orders.id')
                    ->orWhere(fn ($query) => $query
                        ->where('marketing_messages.created_at', '>', now()->subDays(self::REPEAT_INTERVAL_DAYS))
                        ->whereNotIn('marketing_messages.status', [
                            MarketingMessageStatus::Skipped->value, MarketingMessageStatus::Cancelled->value, MarketingMessageStatus::Failed->value,
                        ]))));

        if ($categories !== []) {
            $query->whereExists(fn ($query) => $query->selectRaw('1')->from('order_items')
                ->join('products', 'products.id', '=', 'order_items.product_id')
                ->whereColumn('order_items.order_id', 'orders.id')
                ->whereIn('products.category_id', array_values(array_unique($categories))));
        }

        $this->reachable($query, $options, 'customers.id');

        return $query->orderBy('orders.id')->limit(self::BATCH)->get(['orders.id', 'orders.customer_id'])
            ->map(fn (object $row): array => [
                'key' => (int) $row->id,
                'customer_id' => (int) $row->customer_id,
                'subject_id' => (int) $row->id,
                'dedupe' => 'repeat:'.$row->id,
                'consent_by' => null,
            ])->values()->all();
    }

    /**
     * TC-05: only customers who may be written to on a channel of the chain, members of its segment when it has one.
     *
     * @param  Builder<Customer>|\Illuminate\Database\Query\Builder  $query
     */
    private function reachable(object $query, ChainOptions $options, string $customerColumn): void
    {
        $query->whereNotNull('customers.email_verified_at')
            ->whereNull('customers.anonymized_at')
            ->whereNull('customers.deletion_requested_at')
            ->where('customers.is_blocked', false)
            ->where(function ($query) use ($options): void {
                foreach ($options->channels as $channel) {
                    $query->orWhereNotNull('customers.'.ConsentService::column($channel));
                }
            });

        if ($options->segmentId !== null) {
            $query->whereExists(fn ($query) => $query->selectRaw('1')->from('customer_segment_members')
                ->join('customer_segments', 'customer_segments.id', '=', 'customer_segment_members.segment_id')
                ->whereColumn('customer_segment_members.build_no', 'customer_segments.build_no')
                ->whereColumn('customer_segment_members.customer_id', $customerColumn)
                ->where('customer_segments.id', $options->segmentId));
        }
    }
}
