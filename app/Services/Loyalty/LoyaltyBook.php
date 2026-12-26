<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLot;
use Illuminate\Database\Eloquent\Collection;

/**
 * An account locked by {@see LoyaltyLedger::open()} with its open lots; what the ledger works on until it saves it.
 */
final class LoyaltyBook
{
    /** Points that became available and points that burned in this transaction (LP-09, LP-25). */
    public int $activated = 0;

    public int $burned = 0;

    /**
     * @param  Collection<int, LoyaltyLot>  $lots
     */
    public function __construct(
        public readonly LoyaltyAccount $account,
        public Collection $lots,
    ) {}

    /** `balance + pending − debt`, the sum of the journal (LP-02). */
    public function total(): int
    {
        return $this->account->balance + $this->account->pending - $this->account->debt;
    }
}
