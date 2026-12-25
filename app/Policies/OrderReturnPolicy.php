<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\StockDocumentStatus;
use App\Models\OrderReturn;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Settings\WarehouseSettings;

/**
 * RT-01: `returns.view|create|post`, each together with `orders.view`. Only a draft is edited or deleted; `post` also
 * covers cancelling.
 */
class OrderReturnPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'view');
    }

    public function view(User $user, OrderReturn $return): bool
    {
        return $this->permits($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->permits($user, 'create');
    }

    public function update(User $user, OrderReturn $return): bool
    {
        return $this->permits($user, 'create') && $return->status === StockDocumentStatus::Draft;
    }

    public function delete(User $user, OrderReturn $return): bool
    {
        return $this->permits($user, 'create') && $return->status === StockDocumentStatus::Draft;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function post(User $user, OrderReturn $return): bool
    {
        return $this->permits($user, 'post');
    }

    /** RT-01: nothing is allowed while returns are off, also on a page opened before the switch was turned off. */
    private function permits(User $user, string $action): bool
    {
        return app(WarehouseSettings::class)->returns_enabled
            && $this->allows($user, 'orders.view')
            && $this->allows($user, 'returns.'.$action);
    }
}
