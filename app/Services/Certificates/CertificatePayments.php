<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\AuditAction;
use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Enums\OrderChangeKind;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Events\OrderChangedForReports;
use App\Exceptions\CartChangedException;
use App\Exceptions\CertificateException;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\SalesException;
use App\Models\Cart;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\PaymentNotifier;
use App\Services\Orders\PaymentSummary;
use App\Services\Promo\AttemptScope;
use App\Services\Promo\PromoAttemptGuard;
use App\Services\Telegram\Staff\StaffMessageSync;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Money of certificates on orders (GC-13…GC-15, GC-18, GC-20…GC-24, D-341, D-346). `orders.certificate_amount` is
 * «how much of the order is paid with the certificate now»; it always equals the journal of the certificate for the
 * order with the opposite sign.
 *
 * Every method that takes an order expects it to be locked by the caller's transaction (order, products, variants, the
 * promo code first, D-345) and locks the certificate itself. None of them saves the order unless said so.
 */
final class CertificatePayments
{
    private const ATTEMPTS = 3;

    /** GC-18: the statuses of an order in which a staff member takes or returns a certificate. */
    public const STAFF_STATUSES = [OrderStatus::New, OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Shipped];

    public function __construct(
        private readonly CertificateFeatures $features,
        private readonly CertificateLedger $ledger,
        private readonly CertificateService $certificates,
        private readonly CertificateCode $codes,
        private readonly CertificateGrants $grants,
        private readonly PermissionService $permissions,
        private readonly PromoAttemptGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What a certificate would pay of `$due` kopecks for this customer now; 0 with the reason when it cannot be used.
     * GC-12: always the largest possible amount.
     */
    public function quote(GiftCertificate $certificate, ?int $customerId, int $due): CertificateQuote
    {
        $lookup = $this->certificates->judge($certificate, $customerId);

        return new CertificateQuote($certificate, $lookup->error === null ? max(0, min(Money::fromRubles($certificate->balance), $due)) : 0, $lookup->error);
    }

    /**
     * GC-14: the payment of a new order of a checkout, inside its transaction. The certificate of the cart is read again
     * under lock; the order is not created when the amount differs from the one the page showed. `$shown` null: the
     * caller showed nothing and does not compare.
     *
     * @throws CartChangedException
     */
    public function checkout(Order $order, Cart $cart, ?int $shown, ?GiftCertificate $locked = null): void
    {
        $id = $cart->gift_certificate_id;

        if ($id === null || ! $this->features->enabled()) {
            if ((int) $shown > 0) {
                throw $this->changed();
            }

            return;
        }

        $locked ??= $this->ledger->lock($id);
        $total = Money::fromRubles((string) $order->total);
        $quote = $this->quote($locked, $order->customer_id, $total);

        if ($shown === null ? $quote->error !== null : $quote->amount !== $shown) {
            throw $this->changed();
        }

        if ($quote->amount === 0) {
            return;
        }

        $this->ledger->debit($locked, $quote->amount, $order->id);
        $this->attach($order, $locked->id, $quote->amount);
        $this->syncMethod($order, mayReplace: true);

        $cart->forceFill(['gift_certificate_id' => null])->save();
        // No relation is left on the model: the caller reloads it, the letters read the certificate when they need it.
        $order->save();
    }

    /**
     * D-345: the certificate is locked before the points account; the lock is held until the transaction ends.
     */
    public function lock(int $certificateId): GiftCertificate
    {
        return $this->ledger->lock($certificateId);
    }

    /**
     * GC-18: a code typed by a staff member for this order, or for a new manual order (`$order` not saved yet). Counted
     * by the staff guard; a right code grants the debit of that certificate.
     *
     * @throws AuthorizationException|CertificateException
     */
    public function lookup(User $actor, Order $order, #[\SensitiveParameter] ?string $input, string $ip): CertificateQuote
    {
        $this->assertStaff($actor, $order);

        $scope = AttemptScope::certificateStaff();
        $wait = $this->guard->attempt($ip, (string) $actor->id, $scope);

        if ($wait > 0) {
            throw new CertificateException($this->guard->message($wait, $scope));
        }

        $code = $this->codes->normalize($input);
        $certificate = $code === null ? null : GiftCertificate::query()->listed()->where('code_hash', $this->codes->hash($code))->first();

        if ($certificate === null) {
            throw new CertificateException(__('certificates.messages.not_found'));
        }

        $quote = $this->quote($certificate, $order->customer_id, self::due($order));

        if ($quote->error !== null) {
            throw new CertificateException($quote->error);
        }

        $this->grants->allowRedeem($certificate->id, $order->exists ? $order->id : null, $actor->id);

        return $quote;
    }

    /**
     * «Оплатить сертификатом» of the order card (GC-18). `$expected` is the amount of the preview.
     *
     * @throws AuthorizationException|CertificateException|SalesException
     */
    public function redeemByStaff(int $orderId, int $expectedVersion, int $certificateId, int $expected, User $actor): Order
    {
        return DB::transaction(function () use ($orderId, $expectedVersion, $certificateId, $expected, $actor): Order {
            $order = $this->lockForStaff($orderId, $expectedVersion, $actor);

            if (! $this->grants->mayRedeem($certificateId, $order->id, $actor->id)) {
                throw new CertificateException(__('certificates.messages.not_found'));
            }

            $this->assertSameCertificate($order, $certificateId);
            $locked = $this->ledger->lock($certificateId);
            $quote = $this->quote($locked, $order->customer_id, self::due($order));

            if ($quote->error !== null) {
                throw new CertificateException($quote->error);
            }

            if ($quote->amount === 0) {
                throw new CertificateException(__('certificates.errors.nothing_due'));
            }

            if ($quote->amount !== $expected) {
                throw new CertificateException(__('certificates.errors.balance_changed'));
            }

            $this->ledger->debit($locked, $quote->amount, $order->id, $actor->id);
            $this->attach($order, $locked->id, $quote->amount);
            $this->syncMethod($order);
            $order->setRelation('giftCertificate', $locked);
            $operation = $this->saveStaffChange($order, $locked, $quote->amount, 'certificate', AuditAction::CertificateRedeemedByStaff, $actor);
            $this->grants->spendRedeem($locked->id, $order->id);

            $event = $order->payment_status === PaymentStatus::Paid ? PaymentLedger::EVENT_PAID : PaymentLedger::EVENT_PARTIAL;
            $summary = PaymentSummary::of($order);

            DB::afterCommit(function () use ($order, $operation, $event, $summary, $quote): void {
                try {
                    // A key of its own: the ids of payment rows and of certificate rows overlap.
                    app(PaymentNotifier::class)->announce($order, -$operation, $event, $quote->amount, $summary);
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return $order;
        }, self::ATTEMPTS);
    }

    /**
     * «Вернуть на сертификат» of the order card: the whole payment with the certificate is taken off (GC-18). It returns
     * money, so it works with the switch off too (GC-01).
     *
     * @throws AuthorizationException|CertificateException|SalesException
     */
    public function detachByStaff(int $orderId, int $expectedVersion, User $actor, ?string $creditReason = null): Order
    {
        $credit = app(CreditService::class);
        $owner = $credit->ownerOfOrder($orderId);

        return DB::transaction(function () use ($orderId, $expectedVersion, $actor, $creditReason, $credit, $owner): Order {
            $credit->lockOwner($owner);
            $order = $this->lockForStaff($orderId, $expectedVersion, $actor);
            $dueBefore = PaymentSummary::of($order)->remaining();
            $amount = Money::fromRubles($order->certificate_amount);

            if ($amount <= 0 || $order->gift_certificate_id === null) {
                throw new CertificateException(__('certificates.errors.not_paid_with'));
            }

            $certificate = $this->restore($order, $amount, __('certificates.comments.detach', ['number' => $order->number]), $actor->id);
            $this->syncMethod($order);
            $this->saveStaffChange($order, $certificate, $amount, 'certificate_return', AuditAction::CertificateDetachedByStaff, $actor);
            // CR-08: after the certificate, as at a checkout; what the certificate no longer pays becomes debt.
            $credit->assertMayGrow($order, $dueBefore, $actor, $creditReason);

            return $order;
        }, self::ATTEMPTS);
    }

    /**
     * GC-18: the certificate of a new manual order, in the transaction that creates it.
     *
     * @throws AuthorizationException|CertificateException
     */
    public function payManual(Order $order, int $certificateId, User $actor): void
    {
        $this->assertStaff($actor, $order);

        if (! $this->grants->mayRedeem($certificateId, null, $actor->id)) {
            throw new CertificateException(__('certificates.messages.not_found'));
        }

        $locked = $this->ledger->lock($certificateId);
        $quote = $this->quote($locked, $order->customer_id, self::due($order));

        if ($quote->amount === 0) {
            throw new CertificateException($quote->error ?? __('certificates.errors.nothing_due'));
        }

        $this->ledger->debit($locked, $quote->amount, $order->id, $actor->id);
        $this->attach($order, $locked->id, $quote->amount);
        $this->syncMethod($order, mayReplace: true);
        $order->setRelation('giftCertificate', $locked);
        $order->save();
        $this->history($order, 'certificate', $locked, $quote->amount, $actor->id);
        $this->audit->record(AuditAction::CertificateRedeemedByStaff, $actor, $order, $this->auditData($order, $locked, $quote->amount));
        $this->grants->spendRedeem($locked->id, null);
    }

    /**
     * GC-18: what the certificate of a new manual order would pay of `$total`; read only.
     *
     * @throws AuthorizationException|CertificateException
     */
    public function previewManual(Order $order, int $certificateId, int $total, User $actor): int
    {
        $this->assertStaff($actor, $order);
        $certificate = $this->grants->mayRedeem($certificateId, null, $actor->id) ? GiftCertificate::query()->listed()->find($certificateId) : null;

        if ($certificate === null) {
            throw new CertificateException(__('certificates.messages.not_found'));
        }

        $quote = $this->quote($certificate, $order->customer_id, $total);

        if ($quote->amount === 0) {
            throw new CertificateException($quote->error ?? __('certificates.errors.nothing_due'));
        }

        return $quote->amount;
    }

    /**
     * What a manual order or the order card would still ask for: the total less the returns, the certificate and the
     * money already marked as paid (GC-18).
     */
    public static function due(Order $order): int
    {
        $total = $order->total === null ? 0 : Money::fromRubles($order->total);

        return max(0, $total - Money::fromRubles($order->returned_amount ?? '0') - Money::fromRubles($order->certificate_amount ?? '0') - Money::fromRubles($order->paid_amount ?? '0'));
    }

    /**
     * GC-21: cancelling and deleting give the whole payment back. Nothing, and no query, for an order without one.
     */
    public function restoreAll(Order $order, string $comment, ?int $userId): bool
    {
        $amount = Money::fromRubles($order->certificate_amount ?? '0');

        if ($amount <= 0 || $order->gift_certificate_id === null) {
            return false;
        }

        $this->restore($order, $amount, $comment, $userId);

        return true;
    }

    /**
     * Money back onto the certificate of the order (`restore`, GC-20, GC-21).
     */
    public function restore(Order $order, int $amount, string $comment, ?int $userId): GiftCertificate
    {
        $certificate = $this->credit((int) $order->gift_certificate_id, CertificateOperation::Restore, $amount, ['order_id' => $order->id, 'user_id' => $userId, 'comment' => $comment]);
        $order->forceFill(['certificate_amount' => Money::toRubles(max(0, Money::fromRubles($order->certificate_amount) - $amount))]);
        $order->setRelation('giftCertificate', $certificate);

        return $certificate;
    }

    /**
     * GC-23: the part of a posted return goes to the certificate (`refund`). `orders.certificate_amount` is lowered by
     * the caller before the payment figures are recalculated; here only the certificate is written.
     */
    public function refund(Order $order, OrderReturn $return, int $amount, int $userId): void
    {
        $certificate = $this->credit((int) $order->gift_certificate_id, CertificateOperation::Refund, $amount, ['order_id' => $order->id, 'order_return_id' => $return->id, 'user_id' => $userId]);
        $order->setRelation('giftCertificate', $certificate);
    }

    /**
     * GC-23: cancelling a return takes its part back from the certificate. Refused like any debit for a blocked, voided
     * or expired certificate and when the money was spent; the switch does not matter for an order already placed.
     *
     * @throws CertificateException
     */
    public function takeBack(Order $order, OrderReturn $return, int $amount, int $userId): void
    {
        $locked = $this->ledger->lock((int) $order->gift_certificate_id);

        if (in_array($locked->status, [GiftCertificateStatus::Blocked, GiftCertificateStatus::Voided, GiftCertificateStatus::Expired], true) || $locked->hasExpired()) {
            throw new CertificateException(__('returns.errors.certificate_unusable'));
        }

        if (Money::fromRubles($locked->balance) < $amount) {
            throw new CertificateException(__('returns.errors.certificate_spent'));
        }

        $this->ledger->apply($locked, CertificateOperation::Redeem, -$amount, [
            'order_id' => $order->id, 'order_return_id' => $return->id, 'user_id' => $userId,
            'comment' => __('certificates.comments.return_cancelled', ['number' => $return->number]),
        ]);
        $order->forceFill(['certificate_amount' => Money::toRubles(Money::fromRubles($order->certificate_amount) + $amount)]);
    }

    /**
     * GC-24: whether money returned to the certificate of this order burns at once (its term has passed and «Срок после
     * возврата» is 0).
     */
    public function returnBurns(Order $order): bool
    {
        return app(LoyaltySettings::class)->certificate_restore_days === 0 && ($order->giftCertificate?->hasExpired() ?? false);
    }

    /**
     * GC-20: what saving the order editor moves, given the new total (kopecks): `restore` goes back to the certificate,
     * `redeem` is taken more (only when the staff member ticked it). Reads only; nothing for an order without one.
     *
     * @return array{restore: int, redeem: int, certificate: GiftCertificate|null}
     */
    public function editorPlan(Order $order, int $newTotal, bool $topUp, User $actor): array
    {
        $none = ['restore' => 0, 'redeem' => 0, 'certificate' => null];

        if ($order->gift_certificate_id === null) {
            return $none;
        }

        $amount = Money::fromRubles($order->certificate_amount);
        $left = max(0, $newTotal - Money::fromRubles($order->returned_amount));

        if ($amount > $left) {
            return ['restore' => $amount - $left, 'redeem' => 0, 'certificate' => $order->giftCertificate];
        }

        if (! $topUp || ! $this->mayTopUp($order, $actor)) {
            return $none;
        }

        $certificate = $order->giftCertificate;
        $due = max(0, $left - $amount - Money::fromRubles($order->paid_amount));
        $redeem = $certificate === null ? 0 : $this->quote($certificate, $order->customer_id, $due)->amount;

        return ['restore' => 0, 'redeem' => $redeem, 'certificate' => $certificate];
    }

    /** GC-20: whether the editor offers «Списать с сертификата ещё». */
    public function mayTopUp(Order $order, User $actor): bool
    {
        $certificate = $order->gift_certificate_id === null || ! $this->features->enabled() ? null : $order->giftCertificate;

        return $certificate !== null && $this->permissions->allows($actor, 'gift_certificates.redeem')
            && $this->certificates->judge($certificate, $order->customer_id)->error === null;
    }

    /**
     * GC-20: the editor moves the certificate, after the promo code is locked. The order is saved by the caller.
     *
     * @return array{restore: int, redeem: int}
     */
    public function applyEdit(Order $order, int $newTotal, bool $topUp, User $actor): array
    {
        if ($order->gift_certificate_id === null) {
            return ['restore' => 0, 'redeem' => 0];
        }

        // The certificate is locked first and judged by what the lock read.
        $locked = $this->ledger->lock($order->gift_certificate_id);
        $order->setRelation('giftCertificate', $locked);
        $plan = $this->editorPlan($order, $newTotal, $topUp, $actor);

        if ($plan['restore'] > 0) {
            $this->restore($order, $plan['restore'], __('certificates.comments.edit', ['number' => $order->number]), $actor->id);
            $this->history($order, 'certificate_return', $locked, $plan['restore'], $actor->id);
        } elseif ($plan['redeem'] > 0) {
            $this->ledger->debit($locked, $plan['redeem'], $order->id, $actor->id);
            $this->attach($order, $locked->id, $plan['redeem']);
            $this->history($order, 'certificate', $locked, $plan['redeem'], $actor->id);
            $this->audit->record(AuditAction::CertificateRedeemedByStaff, $actor, $order, $this->auditData($order, $locked, $plan['redeem']));
        }

        return ['restore' => $plan['restore'], 'redeem' => $plan['redeem']];
    }

    /**
     * Money back onto a certificate, whatever its state. What an expired term does with it (GC-24) is the ledger's rule.
     *
     * @param  array{order_id?: int|null, order_return_id?: int|null, user_id?: int|null, comment?: string|null}  $context
     */
    private function credit(int $certificateId, CertificateOperation $kind, int $amount, array $context): GiftCertificate
    {
        return $this->ledger->post($certificateId, $kind, $amount, $context);
    }

    /**
     * GC-15: the snapshot and the payment status of the order; `paid_at` of a fully covered one is the debit.
     */
    private function attach(Order $order, int $certificateId, int $amount): void
    {
        $order->forceFill([
            'gift_certificate_id' => $certificateId,
            'certificate_amount' => Money::toRubles(Money::fromRubles($order->certificate_amount ?? '0') + $amount),
        ]);

        $due = PaymentSummary::of($order);
        $paid = $due->paid >= $due->total;

        $order->forceFill(['payment_status' => $paid ? PaymentStatus::Paid : PaymentStatus::Partial, 'paid_at' => $paid ? ($order->paid_at ?? now()) : null]);
    }

    /**
     * GC-13: the payment method of an order whose certificate replaced it. With nothing due in money the method is the
     * certificate; when money becomes due again (the editor raised the total, the certificate was taken off) the replaced
     * method returns, next to the certificate while that still pays something. `$mayReplace` is for a new order only
     * (checkout, manual order). The order is saved by the caller.
     */
    public function syncMethod(Order $order, bool $mayReplace = false): void
    {
        $original = $order->certificate_payment_method;
        $summary = PaymentSummary::of($order);
        $covered = $summary->certificate > 0 && $summary->total === 0;

        if ($original === null) {
            if ($mayReplace && $covered) {
                $order->forceFill(['certificate_payment_method' => (string) $order->payment_method, 'payment_method' => __('certificates.payment_method')]);
            }

            return;
        }

        $method = match (true) {
            $covered => __('certificates.payment_method'),
            $summary->certificate > 0 && $original !== '' => mb_substr(__('certificates.payment_method_with', ['method' => $original]), 0, 255),
            $summary->certificate > 0 => __('certificates.payment_method'),
            default => $original === '' ? null : $original,
        };
        $order->forceFill(['payment_method' => $method]);
    }

    /**
     * @return int the id of the last journal row of the order
     */
    private function saveStaffChange(Order $order, GiftCertificate $certificate, int $amount, string $field, AuditAction $action, User $actor): int
    {
        $order->manager_id ??= $actor->id;
        $order->version = (int) $order->version + 1;
        $order->updated_by_user_id = $actor->id;
        app(PaymentLedger::class)->sync($order);

        $this->history($order, $field, $certificate, $amount, $actor->id);
        $this->audit->record($action, $actor, $order, $this->auditData($order, $certificate, $amount));

        $operation = (int) $certificate->transactions()->where('order_id', $order->id)->max('id');

        DB::afterCommit(function () use ($order): void {
            try {
                OrderChangedForReports::dispatch($order);
                app(StaffMessageSync::class)->redrawCopies($order);
            } catch (Throwable $e) {
                report($e);
            }
        });

        return $operation;
    }

    private function history(Order $order, string $field, GiftCertificate $certificate, int $amount, int $userId): void
    {
        OrderChange::query()->create([
            'order_id' => $order->id,
            'batch_uuid' => (string) Str::uuid(),
            'kind' => OrderChangeKind::Payment,
            'field' => $field,
            'order_item_id' => null,
            'item_label' => null,
            'old_value' => null,
            'new_value' => $certificate->maskedCode().' · '.Money::format($amount),
            'user_id' => $userId,
            'created_at' => now(),
        ]);
    }

    /**
     * RB-12: numbers and amounts only.
     *
     * @return array<string, string>
     */
    private function auditData(Order $order, GiftCertificate $certificate, int $amount): array
    {
        return ['number' => (string) $order->number, 'certificate' => $certificate->number, 'amount' => Money::toRubles($amount)];
    }

    /**
     * @throws AuthorizationException|CertificateException
     */
    private function assertStaff(User $actor, Order $order): void
    {
        if (! $this->permissions->allows($actor, 'gift_certificates.redeem')
            || ! $this->permissions->allows($actor, $order->exists ? 'orders.update' : 'orders.create')) {
            throw new AuthorizationException;
        }

        if (! $this->features->enabled()) {
            throw new CertificateException(__('certificates.errors.disabled'));
        }

        if ($order->type !== OrderType::Order) {
            throw new CertificateException(__('certificates.errors.orders_only'));
        }

        if ($order->exists && ! in_array($order->status, self::STAFF_STATUSES, true)) {
            throw new CertificateException(__('certificates.errors.order_status'));
        }
    }

    /**
     * @throws AuthorizationException|CertificateException|SalesException
     */
    private function lockForStaff(int $orderId, int $expectedVersion, User $actor): Order
    {
        $order = Order::query()->whereKey($orderId)->lockForUpdate()->first()
            ?? throw new SalesException(__('order_edit.errors.not_found'));

        if (! $this->permissions->allows($actor, 'gift_certificates.redeem') || ! $this->permissions->allows($actor, 'orders.update')) {
            throw new AuthorizationException;
        }

        if ($order->type !== OrderType::Order) {
            throw new CertificateException(__('certificates.errors.orders_only'));
        }

        if (! in_array($order->status, self::STAFF_STATUSES, true)) {
            throw new CertificateException(__('certificates.errors.order_status'));
        }

        if ((int) $order->version !== $expectedVersion) {
            $name = $order->updated_by_user_id === null ? null : User::query()->whereKey($order->updated_by_user_id)->value('name');

            throw new ConcurrentEditException($name, $order->updated_at);
        }

        return $order;
    }

    /**
     * GC-18, GC-19: one certificate per order. Another one is refused while this one pays anything, or has had a part
     * of a return (cancelling that return takes it from the certificate of the order).
     *
     * @throws CertificateException
     */
    private function assertSameCertificate(Order $order, int $certificateId): void
    {
        if ($order->gift_certificate_id === null || $order->gift_certificate_id === $certificateId) {
            return;
        }

        if (Money::fromRubles($order->certificate_amount) > 0 || $order->returns()->where('certificate_refund', '>', 0)->exists()) {
            throw new CertificateException(__('certificates.errors.other_certificate'));
        }
    }

    private function changed(): CartChangedException
    {
        return new CartChangedException([__('certificates.errors.balance_changed')], certificate: true);
    }
}
