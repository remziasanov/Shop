<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Exceptions\CertificateException;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateTransaction;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of certificate balances and journal rows (GC-04, D-345): one transaction, `lockForUpdate()` of the
 * certificate, one journal row, the new balance and status. `balance` always equals the sum of the journal.
 *
 * Lock order (NF-152): request or cart → products → variants → request number → promo code → certificate → points
 * accounts. Issue operations lock the number sequence first and take no other lock but the certificate.
 *
 * @phpstan-type Context array{order_id?: int|null, order_return_id?: int|null, user_id?: int|null, comment?: string|null}
 */
final class CertificateLedger
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CertificateFeatures $features,
        private readonly LoyaltySettings $settings,
    ) {}

    /**
     * The first row of a certificate that was just inserted with `balance = initial_amount`, in the same transaction.
     */
    public function open(GiftCertificate $certificate, ?int $userId): void
    {
        $this->write($certificate->id, CertificateOperation::Issue, Money::fromRubles($certificate->initial_amount), Money::fromRubles($certificate->balance), ['user_id' => $userId]);
    }

    /**
     * Changes the balance by `$delta` kopecks (0 for a change of state only) and writes the row. `$change` is applied to
     * the locked certificate after the status has been derived from the new balance and may override it.
     *
     * @param  Context  $context
     * @param  (Closure(GiftCertificate): mixed)|null  $change
     *
     * @throws CertificateException the balance would become negative
     */
    public function post(int $certificateId, CertificateOperation $kind, int $delta, array $context = [], ?Closure $change = null): GiftCertificate
    {
        return DB::transaction(
            fn (): GiftCertificate => $this->apply($this->lock($certificateId), $kind, $delta, $context, $change),
            self::ATTEMPTS,
        );
    }

    /**
     * {@see post()} on a certificate the caller has already locked with {@see lock()} in its own transaction.
     *
     * Money coming back to a certificate (`restore`, `refund`) also applies GC-24: with «Срок после возврата» set, a term
     * ending sooner is moved to today plus that many days (an `extend` row of 0 follows, an expired certificate works
     * again); with 0, an amount returned to an expired certificate burns at once (an `expire` row of the same sum).
     * A voided certificate is left as it is.
     *
     * @param  Context  $context
     * @param  (Closure(GiftCertificate): mixed)|null  $change
     *
     * @throws CertificateException the balance would become negative
     */
    public function apply(GiftCertificate $locked, CertificateOperation $kind, int $delta, array $context = [], ?Closure $change = null): GiftCertificate
    {
        if ($delta > 0 && $this->returnsToLapsed($locked, $kind)) {
            // GC-24: what had lapsed before the money came back burns as the expiry would burn it; the term is then
            // extended for the returned money only.
            $this->apply($locked, CertificateOperation::Expire, -Money::fromRubles($locked->balance), [],
                fn (GiftCertificate $row) => $row->forceFill(['status' => GiftCertificateStatus::Expired]));
        }

        $balance = Money::fromRubles($locked->balance) + $delta;

        if ($balance < 0) {
            throw new CertificateException(__('certificates.errors.insufficient'));
        }

        $locked->forceFill(['balance' => Money::toRubles($balance)]);

        if (in_array($locked->status, [GiftCertificateStatus::Active, GiftCertificateStatus::Used], true)) {
            $locked->forceFill(['status' => $balance === 0 ? GiftCertificateStatus::Used : GiftCertificateStatus::Active]);
        }

        if ($kind === CertificateOperation::Redeem) {
            $locked->forceFill(['last_used_at' => now()]);
        }

        if ($change !== null) {
            $change($locked);
        }

        $locked->forceFill(['version' => $locked->version + 1])->save();
        $this->write($locked->id, $kind, $delta, $balance, $context);

        if ($delta > 0 && in_array($kind, [CertificateOperation::Restore, CertificateOperation::Refund], true)) {
            $this->afterReturn($locked, $delta, $context);
        }

        return $locked;
    }

    /**
     * Debits a certificate for an order: it must be active, not expired and hold the amount. Ownership of a named
     * certificate is the caller's check.
     *
     * @throws CertificateException
     */
    public function redeem(int $certificateId, int $amount, ?int $orderId = null, ?int $userId = null): GiftCertificate
    {
        return DB::transaction(
            fn (): GiftCertificate => $this->debit($this->lock($certificateId), $amount, $orderId, $userId),
            self::ATTEMPTS,
        );
    }

    /**
     * {@see redeem()} on a certificate the caller has already locked in its own transaction.
     *
     * @throws CertificateException
     */
    public function debit(GiftCertificate $locked, int $amount, ?int $orderId = null, ?int $userId = null): GiftCertificate
    {
        if (! $this->features->enabled()) {
            throw new CertificateException(__('certificates.errors.disabled'));
        }

        if ($locked->status !== GiftCertificateStatus::Active || $locked->hasExpired() || $amount <= 0 || Money::fromRubles($locked->balance) < $amount) {
            throw new CertificateException(__('certificates.errors.balance_changed'));
        }

        return $this->apply($locked, CertificateOperation::Redeem, -$amount, ['order_id' => $orderId, 'user_id' => $userId]);
    }

    /**
     * Money coming back, with a restore term, to a certificate past its term that `shop:loyalty` has not expired yet and
     * that still holds a balance.
     */
    private function returnsToLapsed(GiftCertificate $locked, CertificateOperation $kind): bool
    {
        return in_array($kind, [CertificateOperation::Restore, CertificateOperation::Refund], true)
            && $this->settings->certificate_restore_days > 0
            && in_array($locked->status, [GiftCertificateStatus::Active, GiftCertificateStatus::Used], true)
            && $locked->hasExpired()
            && Money::fromRubles($locked->balance) > 0;
    }

    /**
     * GC-24 for the row just written, under the same lock.
     *
     * @param  Context  $context
     */
    private function afterReturn(GiftCertificate $locked, int $returned, array $context): void
    {
        if ($locked->status === GiftCertificateStatus::Voided) {
            return;
        }

        $days = $this->settings->certificate_restore_days;
        $balance = Money::fromRubles($locked->balance);
        $context = ['comment' => null] + $context;

        if ($days > 0) {
            $until = now()->addDays($days)->endOfDay()->startOfSecond();

            if ($locked->expires_at === null || ! $locked->expires_at->lessThan($until)) {
                return;
            }

            $locked->forceFill(['expires_at' => $until, 'expiry_notified_at' => null]);

            if ($locked->status === GiftCertificateStatus::Expired) {
                $locked->forceFill(['status' => GiftCertificateStatus::Active]);
            }

            $locked->save();
            $this->write($locked->id, CertificateOperation::Extend, 0, $balance, $context);

            return;
        }

        // A blocked one keeps its money until it is unblocked (and then expires as a whole).
        if ($locked->status === GiftCertificateStatus::Blocked || ($locked->status !== GiftCertificateStatus::Expired && ! $locked->hasExpired())) {
            return;
        }

        $balance -= $returned;
        $locked->forceFill(['balance' => Money::toRubles($balance)]);

        if ($balance === 0) {
            $locked->forceFill(['status' => GiftCertificateStatus::Expired]);
        }

        $locked->save();
        $this->write($locked->id, CertificateOperation::Expire, -$returned, $balance, $context);
    }

    public function lock(int $certificateId): GiftCertificate
    {
        return GiftCertificate::query()->listed()->whereKey($certificateId)->lockForUpdate()->firstOrFail();
    }

    /**
     * NF-154: the free text of the rows goes with the personal data of the holder; rows and amounts stay.
     *
     * @param  list<int>  $certificateIds
     */
    public function eraseComments(array $certificateIds): void
    {
        DB::table('gift_certificate_transactions')->whereIn('gift_certificate_id', $certificateIds)->whereNotNull('comment')->update(['comment' => null]);
    }

    /**
     * @param  Context  $context
     */
    private function write(int $certificateId, CertificateOperation $kind, int $delta, int $balanceAfter, array $context): void
    {
        GiftCertificateTransaction::query()->create([
            'gift_certificate_id' => $certificateId,
            'kind' => $kind,
            'amount' => Money::toRubles($delta),
            'balance_after' => Money::toRubles($balanceAfter),
            'order_id' => $context['order_id'] ?? null,
            'order_return_id' => $context['order_return_id'] ?? null,
            'user_id' => $context['user_id'] ?? null,
            'comment' => isset($context['comment']) ? mb_substr($context['comment'], 0, 255) : null,
            'created_at' => now(),
        ]);
    }
}
