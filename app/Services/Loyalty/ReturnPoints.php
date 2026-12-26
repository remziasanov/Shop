<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\LoyaltyTransaction;
use Illuminate\Database\Eloquent\Collection;

/** What posting a return does with points (LP-21, LP-22), worked out before the account is locked. */
final readonly class ReturnPoints
{
    /**
     * @param  Collection<int, LoyaltyTransaction>  $rows  the journal rows of the order
     */
    public function __construct(
        public int $restore,
        public int $revoke,
        public Collection $rows,
    ) {}

    public function isEmpty(): bool
    {
        return $this->restore === 0 && $this->revoke === 0;
    }
}
