<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\LoyaltyOperation;
use Illuminate\Support\Facades\DB;

/**
 * LP-33, D-356: the points block of «Обязательства», from the journal grouped by the (kind, created_at) index and the
 * accounts. Three queries whatever the number of rows. 1 point = 1 rouble.
 */
final class LoyaltyLiabilities
{
    /**
     * @return array{accrued: int, spent: int, restored: int, revoked: int, expired: int, adjusted: int, referrals: int,
     *     balance: int, pending: int, debt: int, expiring: int}
     */
    public function for(ReportPeriod $period): array
    {
        $sums = [];

        foreach (DB::table('loyalty_transactions')
            ->whereIn('kind', array_map(fn (LoyaltyOperation $kind): string => $kind->value, LoyaltyOperation::cases()))
            ->where('created_at', '>=', $period->from->startOfDay()->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $period->to->addDay()->startOfDay()->format('Y-m-d H:i:s'))
            ->groupBy('kind')
            ->selectRaw('kind, sum(points) as points')
            ->get() as $row) {
            $sums[$row->kind] = (int) $row->points;
        }

        $sum = fn (LoyaltyOperation ...$kinds): int => array_sum(array_map(fn (LoyaltyOperation $kind): int => $sums[$kind->value] ?? 0, $kinds));
        $accounts = DB::table('loyalty_accounts')->selectRaw('coalesce(sum(balance), 0) as balance, coalesce(sum(pending), 0) as pending, coalesce(sum(debt), 0) as debt')->first();
        $expiring = DB::table('loyalty_lots')->whereNull('closed_at')->where('expires_at', '>=', now())->where('expires_at', '<=', now()->addDays(30)->endOfDay())->sum('remaining');

        return [
            'accrued' => $sum(LoyaltyOperation::Accrual),
            'spent' => -$sum(LoyaltyOperation::Spend),
            'restored' => $sum(LoyaltyOperation::Restore),
            'revoked' => -$sum(LoyaltyOperation::Revoke),
            'expired' => -$sum(LoyaltyOperation::Expire, LoyaltyOperation::Forfeit),
            'adjusted' => $sum(LoyaltyOperation::Adjust),
            'referrals' => $sum(LoyaltyOperation::ReferralReferrer, LoyaltyOperation::ReferralFriend),
            'balance' => (int) ($accounts->balance ?? 0),
            'pending' => (int) ($accounts->pending ?? 0),
            'debt' => (int) ($accounts->debt ?? 0),
            'expiring' => (int) $expiring,
        ];
    }
}
