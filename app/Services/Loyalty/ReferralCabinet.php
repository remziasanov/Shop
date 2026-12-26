<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\LoyaltyOperation;
use App\Enums\OrderStatus;
use App\Enums\ReferralStatus;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Services\Telegram\MiniApp\MiniAppConfig;
use App\Settings\LoyaltySettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LP-44: the block «Приведи друга» of the signed-in customer: never names, addresses or the reason of a refusal.
 */
final class ReferralCabinet
{
    private const LIST_LIMIT = 20;

    public function __construct(
        private readonly ReferralFeatures $features,
        private readonly ReferralLinks $links,
        private readonly LoyaltySettings $settings,
    ) {}

    /** Whether the cabinet has the tile (no query). */
    public function visible(Customer $customer, CustomerGroup $group): bool
    {
        return $this->features->enabled() && $this->links->mayInvite($customer, $group, false);
    }

    /**
     * Null when the block has nothing to show.
     *
     * @return array{
     *     invite: array{code: string, url: string, telegram: string|null, registered: int, rewarded: int, waiting: int, month_limit: int|null, items: Collection<int, array{date: string, state: string}>}|null,
     *     phone_needed: bool,
     *     friend: array{state: string}|null
     * }|null
     */
    public function view(Customer $customer, CustomerGroup $group): ?array
    {
        if (! $this->features->enabled()) {
            return null;
        }

        $friend = $this->friend($customer);
        $may = $this->links->mayInvite($customer, $group);
        $phoneNeeded = ! $may && $this->links->mayInvite($customer, $group, false);

        if (! $may && ! $phoneNeeded && $friend === null) {
            return null;
        }

        return ['invite' => $may ? $this->invite($customer, $group) : null, 'phone_needed' => $phoneNeeded, 'friend' => $friend];
    }

    /**
     * @return array{state: string}|null
     */
    private function friend(Customer $customer): ?array
    {
        if (! $this->features->used()) {
            return null;
        }

        $referral = LoyaltyReferral::query()->where('friend_id', $customer->id)->first();

        if ($referral === null || $referral->status === ReferralStatus::Rewarded) {
            return null;
        }

        $values = [
            'points' => $this->settings->referral_friend_points,
            'min' => number_format($this->settings->referral_min_order, 0, ',', ' '),
        ];

        $state = match (true) {
            $referral->status === ReferralStatus::Rejected => __('loyalty.referral.friend_rejected'),
            $referral->status === ReferralStatus::Qualified => trans_choice('loyalty.referral.friend_waiting', $referral->friend_points, ['count' => $referral->friend_points]),
            $referral->order_id !== null && $customer->phone_verified_at === null => __('loyalty.referral.friend_phone'),
            $referral->order_id !== null => __('loyalty.referral.friend_checking'),
            // Completed while the function did not work (the hourly step closes the invitation).
            Order::withTrashed()->where('customer_id', $customer->id)->where('status', OrderStatus::Completed->value)->exists() => __('loyalty.referral.friend_rejected'),
            default => __('loyalty.referral.friend_invited', $values),
        };

        return ['state' => $state];
    }

    /**
     * @return array{code: string, url: string, telegram: string|null, registered: int, rewarded: int, waiting: int, month_limit: int|null, items: Collection<int, array{date: string, state: string}>}|null
     */
    private function invite(Customer $customer, CustomerGroup $group): ?array
    {
        $code = $this->links->code($customer, $group);

        if ($code === null) {
            return null;
        }

        $counts = ['registered' => 0, 'rewarded' => 0, 'waiting' => 0];
        $items = collect();
        $monthLimit = null;

        if ($this->features->used()) {
            $rows = DB::table('loyalty_referrals')->where('referrer_id', $customer->id)->groupBy('status')
                ->selectRaw('status, count(*) as total')->pluck('total', 'status');
            $counts = [
                'registered' => (int) $rows->sum(),
                'rewarded' => (int) ($rows[ReferralStatus::Rewarded->value] ?? 0),
                'waiting' => (int) ($rows[ReferralStatus::Qualified->value] ?? 0),
            ];
            $items = LoyaltyReferral::query()->where('referrer_id', $customer->id)->orderByDesc('id')->limit(self::LIST_LIMIT)
                ->get()->map(fn (LoyaltyReferral $referral): array => [
                    'date' => (string) $referral->created_at?->format('d.m.Y'),
                    'state' => __('loyalty.referral.item.'.match (true) {
                        $referral->status === ReferralStatus::Rejected => 'rejected',
                        $referral->referrer_points === 0 && in_array($referral->status, [ReferralStatus::Qualified, ReferralStatus::Rewarded], true) => 'none',
                        $referral->status === ReferralStatus::Rewarded => 'rewarded',
                        $referral->status === ReferralStatus::Qualified => 'waiting',
                        default => 'registered',
                    }),
                ]);

            $limit = $this->settings->referral_monthly_limit;

            if ($limit > 0 && $limit <= $counts['rewarded'] + $counts['waiting']) {
                $thisMonth = DB::table('loyalty_lots')->where('customer_id', $customer->id)->where('source', LoyaltyOperation::ReferralReferrer->value)
                    ->where(fn ($query) => $query->whereNull('closed_at')->orWhereNotNull('activated_at'))
                    ->where('created_at', '>=', now()->startOfMonth()->format('Y-m-d H:i:s'))->count();
                $monthLimit = $thisMonth >= $limit ? $limit : null;
            }
        }

        return [
            'code' => $code,
            'url' => route('referral', ['code' => $code]),
            'telegram' => app(MiniAppConfig::class)->siteLinkFor('ref_'.$code),
            ...$counts,
            'month_limit' => $monthLimit,
            'items' => $items,
        ];
    }
}
