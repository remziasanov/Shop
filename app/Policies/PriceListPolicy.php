<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PriceList;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Pricing\ContractPrices;

/**
 * CP-08: price lists need `price_lists.view` / `price_lists.manage` and contract prices switched on (CP-01).
 */
class PriceListPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->enabled() && $this->allows($user, 'price_lists.view');
    }

    public function view(User $user, PriceList $list): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->enabled() && $this->allows($user, 'price_lists.manage');
    }

    public function update(User $user, PriceList $list): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, PriceList $list): bool
    {
        return $this->create($user);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function enabled(): bool
    {
        return app(ContractPrices::class)->enabled();
    }
}
