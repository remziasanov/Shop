<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\StockDocumentStatus;
use App\Models\StockReceipt;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Settings\WarehouseSettings;

/**
 * RC-01: `stock_receipts.view|create|update|delete|post`. Only a draft is edited or deleted; `post` also covers
 * cancelling a posted receipt.
 */
class StockReceiptPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'view');
    }

    public function view(User $user, StockReceipt $receipt): bool
    {
        return $this->permits($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->permits($user, 'create');
    }

    public function update(User $user, StockReceipt $receipt): bool
    {
        return $this->permits($user, 'update');
    }

    public function delete(User $user, StockReceipt $receipt): bool
    {
        return $this->permits($user, 'delete') && $receipt->status === StockDocumentStatus::Draft;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function post(User $user, StockReceipt $receipt): bool
    {
        return $this->permits($user, 'post');
    }

    /** RC-01: nothing is allowed while receiving is off, also on a page opened before it was switched off. */
    private function permits(User $user, string $action): bool
    {
        return app(WarehouseSettings::class)->receiving_enabled && $this->allows($user, 'stock_receipts.'.$action);
    }
}
