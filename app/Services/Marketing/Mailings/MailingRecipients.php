<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MailingAudience;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Models\Customer;
use App\Models\Mailing;
use App\Services\Marketing\MarketingEligibility;
use App\Services\Segments\SegmentConditions;
use App\Services\Segments\SegmentMembers;
use App\Services\Segments\SegmentQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;
use WeakMap;

/**
 * Who a mailing goes to (ML-16, ML-17): everyone or the members of a segment, with consent on the channel and the basic
 * conditions of {@see MarketingEligibility}, without those who got a mailing recently. The count of the confirmation and
 * the snapshot use the same conditions.
 */
final class MailingRecipients
{
    public const MAX = 20000;

    /** @var WeakMap<Mailing, array{audience: int, recipients: int, without_consent: int, recent: int, channels: array<string, int>}>|null */
    private static ?WeakMap $summaries = null;

    public function __construct(
        private readonly MarketingEligibility $eligibility,
        private readonly SegmentMembers $members,
        private readonly SegmentQuery $segments,
    ) {}

    /**
     * The audience as it is built: the current members of the segment (the snapshot rebuilds it first).
     *
     * @return Builder<Customer>
     */
    public function built(Mailing $mailing): Builder
    {
        return $mailing->audience === MailingAudience::Segment
            ? $this->members->query((int) $mailing->segment_id)
            : SegmentQuery::eligible(Customer::query());
    }

    /**
     * The audience as a build would find it now.
     *
     * @return Builder<Customer>
     */
    public function live(Mailing $mailing): Builder
    {
        if ($mailing->audience !== MailingAudience::Segment) {
            return SegmentQuery::eligible(Customer::query());
        }

        $segment = $mailing->segment_id === null ? null : $mailing->segment()->first();

        try {
            return $segment === null
                ? Customer::query()->whereRaw('1 = 0')
                : $this->segments->customers(SegmentConditions::fromArray($segment->conditions));
        } catch (Throwable) {
            return Customer::query()->whereRaw('1 = 0');
        }
    }

    /**
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public function on(Builder $query, Mailing $mailing, MarketingChannel $channel): Builder
    {
        return $this->withoutRecent($this->eligibility->constrain($query, $channel), $mailing);
    }

    /**
     * {@see summary()} counted once for this loaded mailing: the launch confirmation asks several times in one request,
     * and the next request loads the mailing anew.
     *
     * @return array{audience: int, recipients: int, without_consent: int, recent: int, channels: array<string, int>}
     */
    public function summaryOnce(Mailing $mailing): array
    {
        self::$summaries ??= new WeakMap;

        return self::$summaries[$mailing] ??= $this->summary($mailing);
    }

    /**
     * The numbers of the confirmation. `recipients` counts people, `channels` messages; `recent` those left out only
     * because of the last mailing.
     *
     * @return array{audience: int, recipients: int, without_consent: int, recent: int, channels: array<string, int>}
     */
    public function summary(Mailing $mailing): array
    {
        $channels = $this->channels($mailing);
        $any = fn (Builder $query): Builder => $query->where(function (Builder $either) use ($channels): void {
            foreach ($channels as $channel) {
                $either->orWhere(fn (Builder $one) => $this->eligibility->constrain($one, $channel));
            }
        });
        $audience = $this->live($mailing)->count();
        $consenting = $channels === [] ? 0 : $any($this->live($mailing))->count();
        $recipients = $channels === [] ? 0 : $this->withoutRecent($any($this->live($mailing)), $mailing)->count();
        $perChannel = [];

        foreach ($channels as $channel) {
            $perChannel[$channel->value] = $this->on($this->live($mailing), $mailing, $channel)->count();
        }

        return [
            'audience' => $audience,
            'recipients' => $recipients,
            'without_consent' => $audience - $consenting,
            'recent' => $consenting - $recipients,
            'channels' => $perChannel,
        ];
    }

    /**
     * @return list<MarketingChannel>
     */
    public function channels(Mailing $mailing): array
    {
        return array_values(array_filter(array_map(fn (string $value): ?MarketingChannel => MarketingChannel::tryFrom($value), $mailing->channels ?? [])));
    }

    /**
     * ML-17: received a mailing within N days, or waits for one in another mailing.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    private function withoutRecent(Builder $query, Mailing $mailing): Builder
    {
        if ($mailing->exclude_recent_days <= 0) {
            return $query;
        }

        $since = now()->subDays($mailing->exclude_recent_days);

        // Forced to the rows of the one customer: with stale statistics MySQL may take the index of `kind` and read the
        // whole log for every customer.
        return $query->whereNotExists(fn (QueryBuilder $recent) => $recent->selectRaw('1')->from('marketing_messages as recent')
            ->forceIndex('marketing_messages_customer_id_sent_at_index')
            ->whereColumn('recent.customer_id', 'customers.id')
            ->where('recent.kind', MarketingMessageKind::Mailing->value)
            ->where(fn (QueryBuilder $other) => $other->whereNull('recent.mailing_id')->orWhere('recent.mailing_id', '!=', (int) $mailing->id))
            ->where(fn (QueryBuilder $got) => $got
                ->whereIn('recent.status', [MarketingMessageStatus::Queued->value, MarketingMessageStatus::Sending->value])
                ->orWhere('recent.sent_at', '>=', $since)
                ->orWhere(fn (QueryBuilder $unknown) => $unknown->where('recent.status', MarketingMessageStatus::Unknown->value)
                    ->where('recent.send_started_at', '>=', $since))));
    }
}
