<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\AuditAction;
use App\Exceptions\LoyaltyException;
use App\Models\Customer;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\LoyaltySettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * LP-30: «Начислить или списать баллы» by a staff member: a signed number, a reason, a limit per operation. The same
 * operation forgives a debt (a plus pays it first). Audited; the customer is told without the reason.
 */
final class LoyaltyAdjustments
{
    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyLedger $ledger,
        private readonly LoyaltyNotices $notices,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function may(User $actor): bool
    {
        return $this->features->enabled() && $this->permissions->allows($actor, 'loyalty.adjust');
    }

    /**
     * @throws AuthorizationException|LoyaltyException
     */
    public function adjust(User $actor, int $customerId, int $points, string $reason): void
    {
        if (! $this->may($actor)) {
            throw new AuthorizationException;
        }

        $reason = trim($reason);
        $max = $this->settings->points_manual_max;

        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new LoyaltyException(__('loyalty.errors.reason_required'));
        }

        if ($points === 0) {
            throw new LoyaltyException(__('loyalty.errors.zero'));
        }

        if (abs($points) > $max) {
            throw new LoyaltyException(trans_choice('loyalty.errors.manual_limit', $max, ['count' => $max]));
        }

        $customer = Customer::query()->find($customerId);

        if ($customer === null || $customer->anonymized_at !== null) {
            throw new LoyaltyException(__('loyalty.errors.no_customer'));
        }

        DB::transaction(function () use ($actor, $customer, $points, $reason): void {
            $book = $this->ledger->open($customer->id, create: $points > 0);

            if ($book === null || ($points < 0 && $book->account->balance < -$points)) {
                throw new LoyaltyException(__('loyalty.errors.not_enough'));
            }

            $this->ledger->adjust($book, $points, $actor->id, $reason);
            $this->ledger->save($book);
            $this->audit->record(AuditAction::LoyaltyAdjusted, $actor, $customer, ['points' => $points]);
            $this->notices->adjusted($customer->id, $points);
        }, 3);
    }
}
