<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\CustomerNotificationType;
use App\Enums\LoyaltyOperation;
use App\Models\Customer;
use App\Models\LoyaltyLot;
use App\Models\Order;
use App\Services\Customers\CustomerNotificationService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * LP-09, LP-17, LP-25, LP-30: the cabinet notices and the lines of letters about points. Notices are written after the
 * commit; a failure never reaches the operation.
 */
final class LoyaltyNotices
{
    public function lots(int $customerId, int $activated, int $burned): void
    {
        if ($activated > 0) {
            $this->later($customerId, 'activated_title', trans_choice('loyalty.notice.activated', $activated, ['count' => $activated]));
        }

        if ($burned > 0) {
            $this->later($customerId, 'burned_title', trans_choice('loyalty.notice.burned', $burned, ['count' => $burned]));
        }
    }

    /** LP-17: a staff member spent points of the customer in an order. */
    public function spentByStaff(Order $order, int $points): void
    {
        $this->later((int) $order->customer_id, 'spent_title', trans_choice('loyalty.notice.spent', $points, ['count' => $points, 'number' => $order->number]));
    }

    /** LP-30: a manual operation; the reason is not told. */
    public function adjusted(int $customerId, int $points): void
    {
        $this->later($customerId, 'adjusted_title', trans_choice($points > 0 ? 'loyalty.notice.added' : 'loyalty.notice.removed', abs($points), ['count' => abs($points)]));
    }

    /**
     * LP-09: «Начислено 180 баллов. Будут доступны с 08.01.2027» of a completed order; null when nothing was accrued.
     */
    public function accruedLine(Order $order): ?string
    {
        $points = (int) $order->points_accrued;

        if ($points <= 0) {
            return null;
        }

        // The date of the lot: a later change of the setting does not move it (LP-07).
        $available = LoyaltyLot::query()->where('order_id', $order->id)->where('source', LoyaltyOperation::Accrual->value)->orderBy('id')->first()?->available_at;
        $from = $available !== null && $order->points_accrued_at !== null && $available->greaterThan($order->points_accrued_at->copy()->addMinute())
            ? $available->format('d.m.Y') : null;

        return trans_choice($from === null ? 'loyalty.order.accrued' : 'loyalty.order.accrued_from', $points, ['count' => $points, 'date' => (string) $from]);
    }

    private function later(int $customerId, string $title, string $body): void
    {
        DB::afterCommit(function () use ($customerId, $title, $body): void {
            try {
                $customer = Customer::query()->find($customerId);

                if ($customer !== null) {
                    app(CustomerNotificationService::class)->notify($customer, CustomerNotificationType::LoyaltyPoints, __('loyalty.notice.'.$title), $body, route('customer.bonuses', [], false));
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
