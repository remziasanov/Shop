<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\CompanyRole;
use App\Services\Orders\PayerSnapshot;
use App\Support\Money;

/**
 * One active membership of a customer with the figures of its company, as {@see CompanyAccess} read them.
 */
final class Membership
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $memberId,
        public readonly CompanyRole $role,
        public readonly bool $seesAllOrders,
        public readonly bool $notifyOnOrders,
        public readonly ?string $orderLimit,
        public readonly string $name,
        public readonly string $inn,
        public readonly ?string $kpp,
        public readonly ?string $ogrn,
        public readonly string $legalAddress,
        public readonly ?int $primaryManagerId,
        public readonly bool $blocked,
        public readonly bool $archived,
        public readonly ?int $pinnedGroupId,
        public readonly ?int $priceListId,
        public readonly ?int $managerGroupId,
        public readonly bool $managerBlocked,
    ) {}

    /** CO-09, CO-03: a blocked or archived company cannot be chosen as «buying as». */
    public function usable(): bool
    {
        return ! $this->blocked && ! $this->archived;
    }

    public function mayOrder(): bool
    {
        return $this->usable() && $this->role->mayOrder();
    }

    /** CO-08: the limit (kopecks) a sum of one order is above; only a buyer has one. Null when it fits. */
    public function exceededLimit(int $sum): ?int
    {
        if ($this->role !== CompanyRole::Buyer || $this->orderLimit === null) {
            return null;
        }

        $limit = Money::fromRubles($this->orderLimit);

        return $sum > $limit ? $limit : null;
    }

    /** CO-04: every order of the company, not only the own ones. */
    public function seesAll(): bool
    {
        return $this->role !== CompanyRole::Buyer || $this->seesAllOrders;
    }

    /**
     * The requisites as {@see PayerSnapshot} stores them.
     *
     * @return array{name: string, inn: string, kpp: string|null, ogrn: string|null, legal_address: string}
     */
    public function requisites(): array
    {
        return ['name' => $this->name, 'inn' => $this->inn, 'kpp' => $this->kpp, 'ogrn' => $this->ogrn, 'legal_address' => $this->legalAddress];
    }
}
