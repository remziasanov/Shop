<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\AuditAction;
use App\Models\StockSubscription;
use App\Services\Users\AuditLogger;

/**
 * Deleting «back in stock» requests from the admin panel, with a journal entry without personal data (BS-10, RB-12).
 */
final class StockSubscriptionAdminService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * All requests of one address or Telegram account.
     */
    public function deleteRecipient(StockSubscription $subscription): int
    {
        $count = StockSubscription::query()->where('recipient_key', $subscription->recipient_key)->delete();
        $this->recordDeletion($count);

        return $count;
    }

    public function recordDeletion(int $count, ?int $productId = null): void
    {
        $this->audit->record(AuditAction::StockSubscriptionsDeleted, null, null, ['count' => $count] + ($productId !== null ? ['product_id' => $productId] : []));
    }
}
