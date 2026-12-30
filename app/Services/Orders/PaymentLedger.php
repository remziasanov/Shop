<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\AuditAction;
use App\Enums\OrderChangeKind;
use App\Enums\OrderType;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentStatus;
use App\Events\OrderChangedForReports;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\SalesException;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Returns\RefundMark;
use App\Services\Telegram\Staff\StaffMessageSync;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The append-only payment journal of a request (PS-02…PS-07, D-241). Rows are added or voided, never edited or deleted.
 * `orders.payment_status`, `paid_amount` and `paid_at` are always computed from the journal by {@see sync()}, under the
 * lock of the order. Every operation is one transaction: lock, version check, rights and switch, the row, the summary,
 * the version, the change log and the admin journal (identifiers and amounts only). The status of the request, the stock
 * and the transitions are never touched (PS-05). Customer messages go out after commit (PS-07).
 */
final class PaymentLedger
{
    private const DEADLOCK_ATTEMPTS = 3;

    /** The form value of «Другое»: the text typed next to it is stored as the method. */
    public const OTHER_METHOD = 'other';

    public const EVENT_PAID = 'paid';

    public const EVENT_PARTIAL = 'partial';

    public const EVENT_REFUND = 'refund';

    public function __construct(
        private readonly OrderDeskSettings $desk,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /** PS-01: the switch, `orders.payment` and `orders.view`. */
    public function mayManage(User $user): bool
    {
        return $this->desk->payments_enabled && $this->permissions->allowsAll($user, ['orders.payment', 'orders.view']);
    }

    /**
     * «Отметить оплаченным»: one payment of the whole remainder, now.
     *
     * @param  array<string, mixed>  $auditData
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function markPaid(int $orderId, int $expectedVersion, User $actor, StatusChangeSource $source = StatusChangeSource::Admin, bool $notify = false, array $auditData = []): OrderPayment
    {
        return $this->operate($orderId, $expectedVersion, $actor, $source, $notify, $auditData, function (Order $order) use ($actor, $source): OrderPayment {
            $summary = PaymentSummary::of($order);
            $this->assertAccepts($order);

            if ($summary->remaining() === 0) {
                throw new SalesException(__('payments.errors.already_paid'));
            }

            return $this->write($order, PaymentKind::Payment, $summary->remaining(), now(), $order->payment_method, null, $actor, $source);
        });
    }

    /**
     * «Внести оплату»; also «Оплата получена» of the manual order form.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function recordPayment(int $orderId, int $expectedVersion, PaymentData $data, User $actor, StatusChangeSource $source = StatusChangeSource::Admin): OrderPayment
    {
        return $this->operate($orderId, $expectedVersion, $actor, $source, $data->notify, [], function (Order $order) use ($data, $actor, $source): OrderPayment {
            $this->assertAccepts($order);
            $this->assertAmount($data->amount);

            if (! $data->allowOverpayment && $data->amount > PaymentSummary::of($order)->remaining()) {
                throw new SalesException(__('payments.errors.over_remainder', ['remaining' => Money::format(PaymentSummary::of($order)->remaining())]));
            }

            return $this->write($order, PaymentKind::Payment, $data->amount, $this->moment($order, $data->paidAt), $this->text($data->method, 100), $this->text($data->comment, 255), $actor, $source);
        });
    }

    /**
     * «Оформить возврат»: at most what is paid, with a comment.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function refund(int $orderId, int $expectedVersion, PaymentData $data, User $actor, StatusChangeSource $source = StatusChangeSource::Admin): OrderPayment
    {
        return $this->operate($orderId, $expectedVersion, $actor, $source, $data->notify, [], function (Order $order) use ($data, $actor, $source): OrderPayment {
            $this->assertAmount($data->amount);
            $paid = PaymentSummary::of($order)->paid;

            if ($data->amount > $paid) {
                throw new SalesException(__('payments.errors.over_paid', ['paid' => Money::format($paid)]));
            }

            $comment = $this->text($data->comment, 255) ?? throw new SalesException(__('payments.errors.comment_required'));

            return $this->write($order, PaymentKind::Refund, $data->amount, $this->moment($order, $data->paidAt), null, $comment, $actor, $source);
        }, mayGrowDebt: true, creditReason: $data->creditReason);
    }

    /**
     * RT-13: the refund of a return, at most what is paid. The caller holds the lock of the order inside a transaction,
     * links the row to the return and calls {@see sync()}; the version is the caller's too.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function refundForReturn(Order $order, OrderReturn $return, RefundMark $mark, User $actor, StatusChangeSource $source = StatusChangeSource::Admin): OrderPayment
    {
        if (! $this->mayManage($actor)) {
            throw new AuthorizationException;
        }

        // GC-22: only the part of the return that is not put back on the certificate is money.
        $amount = min(self::moneyPart($return), PaymentSummary::of($order)->paid);

        if ($amount <= 0) {
            throw new SalesException(__('returns.errors.nothing_to_refund'));
        }

        $payment = $this->write($order, PaymentKind::Refund, $amount, $this->moment($order, $mark->paidAt),
            $this->text($mark->method, 100), __('returns.refund_comment', ['number' => $return->number]), $actor, $source);

        $this->log($order, $payment, null, $actor);
        $this->audit->record(AuditAction::OrderPaymentRefunded, $actor, $order,
            ['number' => $order->number, 'amount' => $payment->amount, 'return' => $return->number], $source);

        return $payment;
    }

    /** GC-22: the money of a return (kopecks): what is not put back on the certificate. */
    public static function moneyPart(OrderReturn $return): int
    {
        return max(0, Money::fromRubles($return->refund_amount) - Money::fromRubles($return->certificate_refund ?? '0'));
    }

    /**
     * «Отменить запись»: any operation, with a reason. A payment cannot be voided while the refunds would exceed the
     * remaining payments (the refund is voided first), so the paid amount never goes below zero.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function void(int $orderId, int $expectedVersion, int $paymentId, string $reason, User $actor, StatusChangeSource $source = StatusChangeSource::Admin, ?string $creditReason = null): OrderPayment
    {
        return $this->operate($orderId, $expectedVersion, $actor, $source, false, [], function (Order $order) use ($paymentId, $reason, $actor): OrderPayment {
            $reason = $this->text($reason, 255) ?? throw new SalesException(__('payments.errors.reason_required'));
            $payment = OrderPayment::query()->where('order_id', $order->id)->whereKey($paymentId)->first();

            if ($payment === null || $payment->voided_at !== null) {
                throw new SalesException(__('payments.errors.operation_missing'));
            }

            if ($payment->kind === PaymentKind::Payment) {
                $rows = $this->activeRows($order->id);

                if ($this->sum($rows, PaymentKind::Payment) - Money::fromRubles($payment->amount) < $this->sum($rows, PaymentKind::Refund)) {
                    throw new SalesException(__('payments.errors.void_refund_first'));
                }
            }

            $payment->forceFill(['voided_at' => now(), 'voided_by_user_id' => $actor->id])->save();
            $payment->setAttribute('void_reason', $reason);

            return $payment;
        }, mayGrowDebt: true, creditReason: $creditReason);
    }

    /**
     * PS-03: the summary of the order from the journal. The caller holds the lock of the order inside a transaction.
     * Only the dirty columns of the order are written, the version is left to the caller. `$returnedToCertificate`
     * spares the query when the caller knows that a posted return has put money on the certificate.
     */
    public function sync(Order $order, ?bool $returnedToCertificate = null): void
    {
        $rows = $this->activeRows($order->id);
        $payments = $this->sum($rows, PaymentKind::Payment);
        $refunds = $this->sum($rows, PaymentKind::Refund);
        $paid = max(0, $payments - $refunds);
        // RT-12, D-341: the amount due in money is the total less the posted returns and the certificate.
        $certificate = Money::fromRubles($order->certificate_amount ?? '0');
        $returned = Money::fromRubles($order->returned_amount ?? '0');
        $total = max(0, ($order->total === null ? 0 : Money::fromRubles($order->total)) - $returned - $certificate);

        $status = match (true) {
            // GC-15: paid in full by the certificate (with or without money), or partly and nothing else.
            $certificate > 0 && $paid >= $total => PaymentStatus::Paid,
            $certificate > 0 => PaymentStatus::Partial,
            // Everything went back to the certificate by a return: only when a return really put money on it.
            $paid === 0 && $total === 0 && $returned > 0 && $order->gift_certificate_id !== null
                && ($returnedToCertificate ?? $this->returnedToCertificate($order->id)) => PaymentStatus::Refunded,
            $paid === 0 => $refunds > 0 ? PaymentStatus::Refunded : PaymentStatus::Unpaid,
            $paid >= $total => PaymentStatus::Paid,
            default => PaymentStatus::Partial,
        };

        $paidAt = null;

        if ($status === PaymentStatus::Paid) {
            foreach ($rows as $row) {
                if ($row->kind === PaymentKind::Payment && ($paidAt === null || $row->paid_at->gt($paidAt))) {
                    $paidAt = $row->paid_at;
                }
            }

            // Covered by the certificate alone: the time of the debit, which set it (GC-15).
            $paidAt ??= $certificate > 0 ? ($order->paid_at ?? now()) : null;
        }

        $order->forceFill(['payment_status' => $status, 'paid_amount' => Money::toRubles($paid), 'paid_at' => $paidAt])->save();
    }

    private function returnedToCertificate(int $orderId): bool
    {
        return OrderReturn::query()->where('order_id', $orderId)->where('status', StockDocumentStatus::Posted->value)->where('certificate_refund', '>', 0)->exists();
    }

    /**
     * @param  array<string, mixed>  $auditData
     * @param  Closure(Order): OrderPayment  $operation  runs under the lock of the order
     * @param  bool  $mayGrowDebt  CR-08: the operation may raise the debt of a deferred order; then the limit holds
     */
    private function operate(int $orderId, int $expectedVersion, User $actor, StatusChangeSource $source, bool $notify, array $auditData, Closure $operation, bool $mayGrowDebt = false, ?string $creditReason = null): OrderPayment
    {
        $credit = app(CreditService::class);
        $owner = $mayGrowDebt ? $credit->ownerOfOrder($orderId) : null;

        return DB::transaction(function () use ($orderId, $expectedVersion, $actor, $source, $notify, $auditData, $operation, $mayGrowDebt, $creditReason, $credit, $owner): OrderPayment {
            $credit->lockOwner($owner);

            // A deleted request is not found: payments are refused for it (PS-05).
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first()
                ?? throw new SalesException(__('order_edit.errors.not_found'));

            if (! $this->mayManage($actor)) {
                throw new AuthorizationException;
            }

            if ($order->type === OrderType::Inquiry) {
                throw new SalesException(__('payments.errors.not_for_inquiry'));
            }

            if ((int) $order->version !== $expectedVersion) {
                $name = $order->updated_by_user_id === null ? null : User::query()->whereKey($order->updated_by_user_id)->value('name');

                throw new ConcurrentEditException($name, $order->updated_at);
            }

            $dueBefore = PaymentSummary::of($order)->remaining();
            $payment = $operation($order);

            $order->version = (int) $order->version + 1;
            $order->updated_by_user_id = $actor->id;
            $this->sync($order);

            if ($mayGrowDebt) {
                $credit->assertMayGrow($order, $dueBefore, $actor, $creditReason);
            }

            $voided = $payment->voided_at !== null;
            $reason = $voided ? (string) $payment->getAttribute('void_reason') : null;
            unset($payment['void_reason']);

            $this->log($order, $payment, $reason, $actor);
            $this->audit->record(match (true) {
                $voided => AuditAction::OrderPaymentVoided,
                $payment->kind === PaymentKind::Refund => AuditAction::OrderPaymentRefunded,
                default => AuditAction::OrderPaymentRecorded,
            }, $actor, $order, ['number' => $order->number, 'amount' => $payment->amount, ...$auditData], $source);

            $event = match (true) {
                $voided || ! $notify => null,
                $payment->kind === PaymentKind::Refund => self::EVENT_REFUND,
                $order->payment_status === PaymentStatus::Paid => self::EVENT_PAID,
                default => self::EVENT_PARTIAL,
            };
            $summary = PaymentSummary::of($order);
            $amount = Money::fromRubles($payment->amount);

            DB::afterCommit(function () use ($order, $payment, $event, $summary, $amount, $source): void {
                try {
                    OrderChangedForReports::dispatch($order);

                    if ($event !== null) {
                        app(PaymentNotifier::class)->announce($order, $payment->id, $event, $amount, $summary);
                    }

                    // The «Оплачен» button of the staff messages follows the state (a tap redraws its own message).
                    if ($source === StatusChangeSource::Admin && $this->desk->payment_telegram_button) {
                        app(StaffMessageSync::class)->redrawCopies($order);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return $payment;
        }, self::DEADLOCK_ATTEMPTS);
    }

    private function write(Order $order, PaymentKind $kind, int $amount, CarbonInterface $at, ?string $method, ?string $comment, User $actor, StatusChangeSource $source): OrderPayment
    {
        return OrderPayment::query()->create([
            'order_id' => $order->id,
            'kind' => $kind,
            'amount' => Money::toRubles($amount),
            'method' => $method,
            'paid_at' => $at,
            'comment' => $comment,
            'user_id' => $actor->id,
            'source' => $source,
        ]);
    }

    /**
     * The timeline rows of the order card. The void reason is free text of the staff, wiped by anonymization (NF-85).
     */
    private function log(Order $order, OrderPayment $payment, ?string $reason, User $actor): void
    {
        $rows = $reason !== null
            ? [['payment_void', $payment->amount, null], ['payment_void_reason', null, $reason]]
            : [[$payment->kind === PaymentKind::Refund ? 'refund' : 'payment', null, $payment->amount]];
        $batch = (string) Str::uuid();

        foreach ($rows as [$field, $old, $new]) {
            OrderChange::query()->create([
                'order_id' => $order->id,
                'batch_uuid' => $batch,
                'kind' => OrderChangeKind::Payment,
                'field' => $field,
                'order_item_id' => null,
                'item_label' => null,
                'old_value' => $old,
                'new_value' => $new,
                'user_id' => $actor->id,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * @return list<OrderPayment> the operations that are not voided
     */
    private function activeRows(int $orderId): array
    {
        return array_values(OrderPayment::query()->where('order_id', $orderId)->whereNull('voided_at')->orderBy('id')->get()->all());
    }

    /**
     * @param  list<OrderPayment>  $rows
     */
    private function sum(array $rows, PaymentKind $kind): int
    {
        $sum = 0;

        foreach ($rows as $row) {
            if ($row->kind === $kind) {
                $sum += Money::fromRubles($row->amount);
            }
        }

        return $sum;
    }

    private function assertAccepts(Order $order): void
    {
        if (! PaymentSummary::acceptsPayments($order)) {
            throw new SalesException(__(PaymentSummary::of($order)->total === 0 ? 'payments.errors.not_required' : 'payments.errors.closed_status'));
        }
    }

    private function assertAmount(int $amount): void
    {
        // decimal(12,2).
        if ($amount <= 0 || $amount > 999_999_999_999) {
            throw new SalesException(__('payments.errors.amount_invalid'));
        }
    }

    /** Not in the future and not before the request was created (to the minute, as the form gives it). */
    private function moment(Order $order, ?CarbonInterface $at): CarbonInterface
    {
        $at ??= now();

        if ($at->gt(now()->endOfMinute())) {
            throw new SalesException(__('payments.errors.date_future'));
        }

        if ($order->created_at !== null && $at->lt($order->created_at->copy()->startOfMinute())) {
            throw new SalesException(__('payments.errors.date_before_order'));
        }

        return $at;
    }

    private function text(?string $value, int $max): ?string
    {
        $value = $value === null ? '' : trim($value);

        if (mb_strlen($value) > $max) {
            throw new SalesException(__('order_edit.errors.too_long'));
        }

        return $value === '' ? null : $value;
    }
}
