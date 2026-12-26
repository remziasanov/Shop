<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\CertificateBasis;
use App\Enums\CertificateBatchStatus;
use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Exceptions\CertificateException;
use App\Models\DocumentSequence;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateBatch;
use App\Models\GiftCertificateTransaction;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What the single and the batch issue share (GC-02, GC-05, GC-08): the public number «ПС-000123», the daily limit of a
 * staff member and the creation of one certificate. Everything runs inside the caller's transaction.
 */
final class CertificateIssuing
{
    public const SEQUENCE = 'gift_certificate';

    public const PREFIX = 'ПС-';

    private const CODE_ATTEMPTS = 5;

    public function __construct(
        private readonly CertificateCode $codes,
        private readonly CertificateLedger $ledger,
        private readonly CertificateFeatures $features,
        private readonly LoyaltySettings $settings,
    ) {}

    /**
     * Takes the lock of the number sequence: it serializes everything that raises the liabilities, so the daily limit
     * cannot be passed by two requests at once. Call it before any certificate is locked.
     */
    public function lockIssuing(): DocumentSequence
    {
        return DocumentSequence::query()->where('type', self::SEQUENCE)->lockForUpdate()->first()
            ?? throw new RuntimeException('The certificate number sequence is missing; run the migrations.');
    }

    /**
     * GC-08: the sum a staff member has put into certificates today (issues, raising adjustments and the rest of the
     * running batches) plus `$amount` must stay within the limit. Call it after {@see lockIssuing()}.
     *
     * @throws CertificateException
     */
    public function assertDailyLimit(int $userId, int $amount): void
    {
        $limit = $this->settings->certificate_daily_issue_limit * 100;

        if ($limit <= 0) {
            return;
        }

        // Locking reads: MySQL must see what was committed while this transaction waited for the sequence.
        $spent = 0;

        foreach (GiftCertificateTransaction::query()
            ->where('user_id', $userId)
            ->whereIn('kind', [CertificateOperation::Issue->value, CertificateOperation::Adjust->value])
            ->where('created_at', '>=', CarbonImmutable::now()->startOfDay())
            ->where('amount', '>', 0)
            ->lockForUpdate()
            ->pluck('amount') as $rubles) {
            $spent += Money::fromRubles((string) $rubles);
        }

        foreach (GiftCertificateBatch::query()
            ->where('issued_by_user_id', $userId)
            ->whereIn('status', [CertificateBatchStatus::Pending->value, CertificateBatchStatus::Running->value])
            ->lockForUpdate()
            ->get() as $batch) {
            $spent += max(0, $batch->count - $batch->issued) * Money::fromRubles($batch->amount);
        }

        if ($spent + $amount > $limit) {
            throw new CertificateException(__('certificates.errors.daily_limit', [
                'limit' => Money::format($limit),
                'left' => Money::format(max(0, $limit - $spent)),
            ]));
        }
    }

    /**
     * GC-05: whole rubles from 100 to the largest nominal of the settings.
     *
     * @throws CertificateException
     */
    public function assertAmount(int $amount): void
    {
        $min = CertificateFeatures::MIN_AMOUNT_RUBLES;
        $max = $this->features->maxAmountRubles();

        if ($amount % 100 !== 0 || $amount < $min * 100 || $amount > $max * 100) {
            throw new CertificateException(__('certificates.errors.amount_range', [
                'min' => Money::format($min * 100),
                'max' => Money::format($max * 100),
            ]));
        }
    }

    /**
     * GC-08: not earlier than tomorrow, valid until the end of the day; null = no expiry.
     *
     * @throws CertificateException
     */
    public function expiry(?CarbonInterface $date): ?CarbonImmutable
    {
        if ($date === null) {
            return null;
        }

        $expires = CarbonImmutable::instance($date)->setTimezone(config('app.timezone'))->endOfDay()->startOfSecond();

        if ($expires->lessThan(CarbonImmutable::now()->addDay()->startOfDay())) {
            throw new CertificateException(__('certificates.errors.expiry_past'));
        }

        return $expires;
    }

    /**
     * @throws CertificateException
     */
    public function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new CertificateException(__('certificates.errors.reason_required'));
        }

        return $reason;
    }

    /**
     * One new certificate with its code and the first journal row. A hash collision repeats the generation. The caller
     * marks the feature as used, once per transaction.
     *
     * @param  array<string, mixed>  $attributes  column => value beyond the code, number, balance and status
     */
    public function create(int $amount, CertificateBasis $basis, string $reason, ?CarbonInterface $expiresAt, int $userId, array $attributes = []): GiftCertificate
    {
        $sequence = $this->lockIssuing();
        $sequence->forceFill(['last_number' => $sequence->last_number + 1])->save();
        $number = self::PREFIX.str_pad((string) $sequence->last_number, 6, '0', STR_PAD_LEFT);

        for ($attempt = 1; ; $attempt++) {
            $code = $this->codes->generate();

            try {
                // A savepoint of its own, so a duplicate does not spoil the outer transaction.
                $certificate = DB::transaction(function () use ($code, $number, $amount, $basis, $reason, $expiresAt, $userId, $attributes): GiftCertificate {
                    $certificate = new GiftCertificate;
                    $certificate->forceFill($attributes + [
                        'number' => $number,
                        'code_hash' => $this->codes->hash($code),
                        'code_encrypted' => $this->codes->encrypt($code),
                        'code_tail' => substr($code, -CertificateCode::GROUP),
                        'initial_amount' => Money::toRubles($amount),
                        'balance' => Money::toRubles($amount),
                        'status' => GiftCertificateStatus::Active,
                        'expires_at' => $expiresAt,
                        'basis' => $basis,
                        'reason' => $reason,
                        'issued_by_user_id' => $userId,
                        'version' => 0,
                    ])->save();

                    return $certificate;
                });

                break;
            } catch (UniqueConstraintViolationException) {
                if ($attempt >= self::CODE_ATTEMPTS) {
                    // Without the previous exception: its bindings hold the hash and the encrypted code.
                    throw new RuntimeException('Could not create a certificate with a unique code.');
                }
            }
        }

        $this->ledger->open($certificate, $userId);

        return $certificate;
    }
}
