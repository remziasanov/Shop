<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\Customer;

/**
 * NF-154, LP-32: anonymization empties the points account (`forfeit`) and clears the free text of the journal; numbers
 * and links to orders stay. Inside the anonymizer's transaction.
 */
final class LoyaltyPersonalData
{
    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltyLedger $ledger,
        private readonly ReferralPersonalData $referrals,
    ) {}

    public function anonymize(Customer $customer): void
    {
        // Before the own account is emptied: the other side of an invitation loses its waiting bonus.
        $this->referrals->anonymize($customer);

        if (! $this->features->used()) {
            return;
        }

        $book = $this->ledger->open($customer->id);

        if ($book !== null) {
            $this->ledger->forfeit($book);
            $this->ledger->save($book);
        }

        $this->ledger->eraseComments($customer->id);
    }
}
