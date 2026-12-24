<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\StockDocumentStatus;
use App\Models\StockReceipt;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * RC-01: `stock_receipts.view|create|update|delete|post`. Only a draft is edited or deleted; `post` also covers
 * cancelling a posted receipt.
 */
class StockReceiptPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'stock_receipts.view');
    }

    public function view(User $user, StockReceipt $receipt): bool
    {
        return $this->allows($user, 'stock_receipts.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'stock_receipts.create');
    }

    public function update(User $user, StockReceipt $receipt): bool
    {
        return $this->allows($user, 'stock_receipts.update');
    }

    public function delete(User $user, StockReceipt $receipt): bool
    {
        return $this->allows($user, 'stock_receipts.delete') && $receipt->status === StockDocumentStatus::Draft;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function post(User $user, StockReceipt $receipt): bool
    {
        return $this->allows($user, 'stock_receipts.post');
    }
}
