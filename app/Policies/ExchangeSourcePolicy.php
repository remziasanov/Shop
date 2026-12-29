<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ExchangeSource;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * IX-10: `exchange.view` reads sources and the journal, `exchange.manage` changes them.
 */
class ExchangeSourcePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'exchange.view');
    }

    public function view(User $user, ExchangeSource $source): bool
    {
        return $this->allows($user, 'exchange.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'exchange.manage');
    }

    public function update(User $user, ExchangeSource $source): bool
    {
        return $this->allows($user, 'exchange.manage');
    }

    public function delete(User $user, ExchangeSource $source): bool
    {
        return $this->allows($user, 'exchange.manage');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
