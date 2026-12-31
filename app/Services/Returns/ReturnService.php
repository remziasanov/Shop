<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\OrderStatus;
use App\Enums\ReturnDisposition;
use App\Enums\ReturnReason;
use App\Exceptions\ReturnException;
use App\Exceptions\SalesException;
use App\Exceptions\StaleDocumentException;
use App\Exceptions\StockOperationException;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Orders\PaymentSummary;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Returns of completed orders and picked up reservations (RT-01…RT-13), the entry point of the callers: drafts are
 * handled by {@see ReturnDrafts}, posting by {@see ReturnPosting}, figures by {@see ReturnLines} and
 * {@see ReturnPreviews}.
 *
 * @phpstan-type LineInput array{order_item_id?: mixed, order_item_component_id?: mixed, qty?: mixed, disposition?: mixed, amount?: mixed}
 */
final class ReturnService
{
    /** Lines of one return: the printed statement stays within the memory of the hosting. */
    public const MAX_LINES = 500;

    public function __construct(
        private readonly ReturnLines $lines,
        private readonly ReturnPreviews $previews,
        private readonly ReturnDrafts $drafts,
        private readonly ReturnPosting $posting,
        private readonly WarehouseSettings $settings,
    ) {}

    /**
     * RT-02: why no return can be made for this order now, or null. The switch is checked by the caller.
     */
    public function blockReason(Order $order): ?string
    {
        if (! $this->isReturnable($order)) {
            return __('returns.blocked.status');
        }

        foreach ($order->items as $item) {
            if ($item->qty > $item->returned_qty) {
                return null;
            }
        }

        return __('returns.blocked.nothing_left');
    }

    /** RT-02: a completed order or a picked up reservation that is not deleted. */
    public function isReturnable(Order $order): bool
    {
        return $this->lines->isReturnable($order);
    }

    /** RT-02: days since completion beyond the limit of the settings, or null (a warning, never a ban). */
    public function lateDays(Order $order): ?int
    {
        $limit = $this->settings->returns_warn_days;

        if ($limit <= 0 || $order->completed_at === null) {
            return null;
        }

        $days = (int) $order->completed_at->copy()->startOfDay()->diffInDays(now()->startOfDay());

        return $days > $limit ? $days : null;
    }

    /**
     * RT-05: every position of the order with what is left of it, in the order of the order; a bundle line by its
     * components (BN-42). `$excluded` is a posted return left out of the figures.
     *
     * @return array<int|string, ReturnLineState> by {@see ReturnLineState::keyOf()}
     */
    public function lineStates(Order $order, ?int $excluded = null): array
    {
        return $this->lines->lineStates($order, $excluded);
    }

    /** RT-04: what a line of this reason does with the goods by default. */
    public function defaultDisposition(ReturnReason $reason): ReturnDisposition
    {
        return $this->lines->defaultDisposition($reason);
    }

    /** RT-11: the delivery price that is not yet returned by other posted returns, kopecks. */
    public function deliveryLeft(Order $order, ?int $excluded = null): int
    {
        return $this->lines->deliveryLeft($order, $excluded);
    }

    /**
     * RT-06: what posting would do; nothing is written.
     *
     * @return array{lines: list<array{title: string, qty: int, disposition: ReturnDisposition, amount: int, calculated: int, stock: int|null, after: int|null, warnings: list<string>}>, goods: int, delivery: int, refund: int, applied: list<string>, certificate: array{part: int, min: int, max: int}|null, points: array{restore: int, revoke: int, kept: bool}|null}
     */
    public function preview(OrderReturn $return): array
    {
        return $this->previews->preview($return);
    }

    /**
     * GC-22: the part of a draft that would go to the certificate by the setting (kopecks); the stored part of a posted
     * return. 0, and no query, for an order without one.
     */
    public function certificatePart(OrderReturn $return): int
    {
        return $this->previews->certificatePart($return);
    }

    /**
     * @param  array{reason?: mixed, reason_comment?: mixed, delivery_refund?: mixed, lines?: list<LineInput>}  $data
     */
    public function create(int $orderId, array $data, User $user): OrderReturn
    {
        return $this->drafts->create($orderId, $data, $user);
    }

    /**
     * @param  array{reason?: mixed, reason_comment?: mixed, delivery_refund?: mixed, lines?: list<LineInput>}  $data
     */
    public function update(int $returnId, array $data, int $version, User $user): OrderReturn
    {
        return $this->drafts->update($returnId, $data, $version, $user);
    }

    public function delete(int $returnId, int $version, User $user): void
    {
        $this->drafts->delete($returnId, $version, $user);
    }

    /**
     * The drafts of a request that is being deleted go with it (RT-21). A posted return refuses the deletion. The caller
     * holds the lock of the order.
     *
     * @throws ReturnException
     */
    public function removeForDeletedOrder(Order $order, ?User $user): void
    {
        $this->drafts->removeForDeletedOrder($order, $user);
    }

    /**
     * RT-06: posts the draft. `$orderVersion` and `$version` are what the person saw. `$markUsed` false is for the demo
     * data only: it leaves `returns_used_at` (RT-16) as it is, so a shop that never used returns sees none in reports.
     * `$certificatePart` is the part the staff member chose to put back on the certificate (GC-22, kopecks); null takes
     * the calculated one.
     *
     * @throws ReturnException|StaleDocumentException|AuthorizationException
     */
    public function post(int $returnId, int $orderVersion, int $version, User $user, ?RefundMark $refund = null, bool $notify = false, bool $markUsed = true, ?int $certificatePart = null): OrderReturn
    {
        return $this->posting->post($returnId, $orderVersion, $version, $user, $refund, $notify, $markUsed, $certificatePart);
    }

    /**
     * RT-09: undoes a posted return made by mistake: the goods put back to stock are taken again (all or nothing), the
     * summaries are recalculated. A promo code released by the return is not taken back.
     *
     * @throws ReturnException|StaleDocumentException|StockOperationException|SalesException|AuthorizationException
     */
    public function cancel(int $returnId, string $reason, int $version, User $user): OrderReturn
    {
        return $this->posting->cancel($returnId, $reason, $version, $user);
    }

    /**
     * CR-08: what cancelling a posted return would exceed the credit limit by, for the confirmation; null when nothing.
     * The cancellation checks it again under lock.
     */
    public function creditWarning(OrderReturn $return): ?string
    {
        $credit = app(CreditService::class);

        if (! $credit->enabled()) {
            return null;
        }

        $order = $return->order;

        if ($order->credit_account_id === null || $order->status === OrderStatus::Cancelled) {
            return null;
        }

        $account = $order->creditAccount;
        $summary = PaymentSummary::of($order);
        // The goods are owed again, what the return put on the certificate pays for them again.
        $due = max(0, Money::fromRubles((string) ($order->total ?? '0')) - ($summary->returned - Money::fromRubles($return->refund_amount))
            - $summary->certificate - Money::fromRubles($return->certificate_refund ?? '0') - $summary->paid);

        return $account === null || $due <= $summary->remaining() ? null : $credit->exceeds($account, $order->id, $due);
    }

    /**
     * RT-13: «Отметить возврат денег» on a posted return that has no active refund yet.
     *
     * @throws ReturnException|StaleDocumentException|AuthorizationException
     */
    public function markRefunded(int $returnId, int $version, RefundMark $mark, User $user, bool $notify = false): OrderReturn
    {
        return $this->posting->markRefunded($returnId, $version, $mark, $user, $notify);
    }
}
