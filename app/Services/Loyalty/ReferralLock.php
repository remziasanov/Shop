<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\LoyaltyAccount;
use App\Models\LoyaltyReferral;

/**
 * An invitation held under its row lock together with the points accounts of both sides (D-345). The books are opened
 * once, on demand, shared by everything the transaction does with these accounts and written by {@see save()} (NF-151).
 */
final class ReferralLock
{
    /** @var array<int, LoyaltyBook> */
    private array $books = [];

    /**
     * @param  array<int, LoyaltyAccount>  $accounts  the locked accounts that exist, by customer id
     */
    public function __construct(
        public readonly LoyaltyReferral $referral,
        private readonly LoyaltyLedger $ledger,
        private readonly array $accounts,
    ) {}

    /** The book of one side; an account that does not exist yet is made only with `$create`. */
    public function book(int $customerId, bool $create = false): ?LoyaltyBook
    {
        if (! isset($this->books[$customerId])) {
            $book = isset($this->accounts[$customerId])
                ? $this->ledger->openLocked($this->accounts[$customerId])
                : ($create ? $this->ledger->open($customerId, create: true) : null);

            if ($book === null) {
                return null;
            }

            $this->books[$customerId] = $book;
        }

        return $this->books[$customerId];
    }

    public function save(): void
    {
        foreach ($this->books as $book) {
            $this->ledger->save($book);
        }
    }
}
