<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ExchangeRun;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * IX-10: the journal is written by the exchange itself and only read in the admin.
 */
class ExchangeRunPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'exchange.view');
    }

    public function view(User $user, ExchangeRun $run): bool
    {
        return $this->allows($user, 'exchange.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ExchangeRun $run): bool
    {
        return false;
    }

    public function delete(User $user, ExchangeRun $run): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
