<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\ReturnDisposition;
use App\Enums\StockDocumentStatus;
use App\Exceptions\ReturnException;
use App\Exceptions\StaleDocumentException;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The locks and checks every write of a return starts with (NF-110, NF-111). The class using it has `$lines`.
 */
trait ReturnGuards
{
    private function orderIdOf(int $returnId): int
    {
        return (int) (OrderReturn::query()->whereKey($returnId)->value('order_id') ?? throw ReturnException::make('missing'));
    }

    private function lockOrder(int $orderId): Order
    {
        return Order::query()->whereKey($orderId)->lockForUpdate()->first() ?? throw ReturnException::make('order_missing');
    }

    private function lockReturn(int $returnId): OrderReturn
    {
        return OrderReturn::query()->whereKey($returnId)->lockForUpdate()->first() ?? throw ReturnException::make('missing');
    }

    private function assertReturnable(Order $order): void
    {
        if (! $this->lines->isReturnable($order)) {
            throw ReturnException::make('status');
        }
    }

    private function assertDraft(OrderReturn $return, int $version): void
    {
        $this->assertVersion($return, $version);

        if ($return->status !== StockDocumentStatus::Draft) {
            throw ReturnException::make('not_draft');
        }
    }

    private function assertVersion(OrderReturn $return, int $version): void
    {
        if ($return->version !== $version) {
            $name = User::query()->whereKey($return->posted_by_user_id ?? $return->created_by_user_id)->value('name');

            throw new StaleDocumentException(is_string($name) ? $name : null, $return->updated_at);
        }
    }

    private function authorize(User $user, string $ability, OrderReturn|string $subject): void
    {
        Gate::forUser($user)->authorize($ability, $subject);
    }

    /**
     * RT-25: numbers, amounts, units and source only.
     *
     * @param  Collection<int, OrderReturnItem>|\Illuminate\Database\Eloquent\Collection<int, OrderReturnItem>|null  $lines
     * @return array<string, mixed>
     */
    private function auditData(OrderReturn $return, Order $order, ?Collection $lines = null): array
    {
        $lines ??= $return->items()->get();

        return [
            'number' => $order->number,
            'return' => $return->number,
            'amount' => $return->refund_amount,
            'restocked' => (int) $lines->where('disposition', ReturnDisposition::Restock)->sum('qty'),
            'written_off' => (int) $lines->where('disposition', ReturnDisposition::WriteOff)->sum('qty'),
        ];
    }
}
