<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\AuditAction;
use App\Enums\CertificateBasis;
use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Exceptions\CertificateException;
use App\Jobs\SendGiftCertificate;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateTransaction;
use App\Models\User;
use App\Services\Promo\AttemptScope;
use App\Services\Promo\PromoAttemptGuard;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Staff and visitor operations on gift certificates (GC-05, GC-11, GC-26, GC-32). Every action checks the right here,
 * whatever the interface showed, works under the certificate lock with the version of the opened form and writes the
 * action journal (GC-34) — numbers and amounts only, never a code or a recipient.
 */
final class CertificateService
{
    /** GC-31: minutes between two letters of one certificate. */
    public const RESEND_MINUTES = 10;

    public function __construct(
        private readonly CertificateFeatures $features,
        private readonly CertificateIssuing $issuing,
        private readonly CertificateLedger $ledger,
        private readonly CertificateCode $codes,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly PromoAttemptGuard $guard,
    ) {}

    /**
     * @throws AuthorizationException|CertificateException
     */
    public function issue(User $actor, IssueData $data): GiftCertificate
    {
        $this->authorize($actor, 'gift_certificates.create');
        $this->assertEnabled();
        $this->issuing->assertAmount($data->amount);

        $reason = $this->issuing->reason($data->reason);
        $expires = $this->issuing->expiry($data->expiresAt);
        $sale = $this->sale($data);
        $recipient = $this->recipient($data->recipientName, $data->recipientEmail, $data->message, $data->customerId);

        return DB::transaction(function () use ($actor, $data, $reason, $expires, $sale, $recipient): GiftCertificate {
            $this->issuing->lockIssuing();
            $this->issuing->assertDailyLimit($actor->id, $data->amount);

            $certificate = $this->issuing->create($data->amount, $data->basis, $reason, $expires, $actor->id, $sale + $recipient);
            $this->features->markUsed();

            $this->audit->record(AuditAction::CertificateIssued, $actor, $certificate, [
                'number' => $certificate->number,
                'amount' => $certificate->initial_amount,
                'basis' => $certificate->basis->value,
                'expires_at' => $expires?->toDateString(),
            ]);

            return $certificate;
        }, 3);
    }

    /**
     * GC-26: no payment while blocked; money still comes back to the certificate.
     */
    public function block(User $actor, GiftCertificate $certificate, string $reason, int $version): GiftCertificate
    {
        $reason = $this->issuing->reason($reason);

        return $this->change($actor, 'gift_certificates.update', $certificate, $version, function (GiftCertificate $locked) use ($actor, $reason): GiftCertificate {
            $this->assertStatus($locked, GiftCertificateStatus::Active, GiftCertificateStatus::Used);

            $locked->forceFill(['status' => GiftCertificateStatus::Blocked, 'blocked_at' => now(), 'blocked_reason' => $reason, 'version' => $locked->version + 1])->save();
            $this->audit->record(AuditAction::CertificateBlocked, $actor, $locked, ['number' => $locked->number]);

            return $locked;
        });
    }

    public function unblock(User $actor, GiftCertificate $certificate, int $version): GiftCertificate
    {
        return $this->change($actor, 'gift_certificates.update', $certificate, $version, function (GiftCertificate $locked) use ($actor): GiftCertificate {
            $this->assertStatus($locked, GiftCertificateStatus::Blocked);

            $unblocked = ['blocked_at' => null, 'blocked_reason' => null];
            $status = Money::fromRubles($locked->balance) === 0 ? GiftCertificateStatus::Used : GiftCertificateStatus::Active;
            $this->audit->record(AuditAction::CertificateUnblocked, $actor, $locked, ['number' => $locked->number]);

            // The term ran out while it was blocked: it expires now, with the journal row (GC-25).
            if ($locked->hasExpired()) {
                return $this->ledger->post($locked->id, CertificateOperation::Expire, -Money::fromRubles($locked->balance), ['user_id' => $actor->id],
                    fn (GiftCertificate $row) => $row->forceFill($unblocked + ['status' => GiftCertificateStatus::Expired]));
            }

            $locked->forceFill($unblocked + ['status' => $status, 'version' => $locked->version + 1])->save();

            return $locked;
        });
    }

    /**
     * GC-26: a later date; an expired certificate gets the burnt balance back.
     */
    public function extend(User $actor, GiftCertificate $certificate, CarbonInterface $date, int $version): GiftCertificate
    {
        $expires = $this->issuing->expiry($date);

        return $this->change($actor, 'gift_certificates.update', $certificate, $version, function (GiftCertificate $locked) use ($actor, $expires): GiftCertificate {
            $this->assertStatus($locked, GiftCertificateStatus::Active, GiftCertificateStatus::Used, GiftCertificateStatus::Blocked, GiftCertificateStatus::Expired);

            if ($expires === null || $locked->expires_at === null || $expires->lessThanOrEqualTo($locked->expires_at)) {
                throw new CertificateException(__('certificates.errors.extend_earlier'));
            }

            $expired = $locked->status === GiftCertificateStatus::Expired;
            $burnt = $expired ? $this->burnt($locked) : 0;

            $result = $this->ledger->post($locked->id, CertificateOperation::Extend, $burnt, ['user_id' => $actor->id], function (GiftCertificate $row) use ($expires, $expired): void {
                $row->forceFill(['expires_at' => $expires, 'expiry_notified_at' => null]);

                if ($expired) {
                    $row->forceFill(['status' => Money::fromRubles($row->balance) === 0 ? GiftCertificateStatus::Used : GiftCertificateStatus::Active]);
                }
            });

            $this->audit->record(AuditAction::CertificateExtended, $actor, $result, ['number' => $result->number, 'expires_at' => $expires->toDateString()]);

            return $result;
        });
    }

    /**
     * GC-26: a signed correction of the balance with a reason; raising it counts into the daily limit.
     */
    public function adjust(User $actor, GiftCertificate $certificate, int $delta, string $reason, int $version): GiftCertificate
    {
        $reason = $this->issuing->reason($reason);

        return DB::transaction(function () use ($actor, $certificate, $delta, $reason, $version): GiftCertificate {
            $this->authorize($actor, 'gift_certificates.adjust');

            if ($delta === 0) {
                throw new CertificateException(__('certificates.errors.adjust_zero'));
            }

            // Lock order of a raise (NF-152, D-345): the sequence, then the certificate, then the day's sum. Reading the
            // sum first would lock ledger ranges a debit of this certificate inserts into, and the two would deadlock.
            if ($delta > 0) {
                $this->issuing->lockIssuing();
            }

            return $this->change($actor, 'gift_certificates.adjust', $certificate, $version, function (GiftCertificate $locked) use ($actor, $delta, $reason): GiftCertificate {
                $this->assertStatus($locked, GiftCertificateStatus::Active, GiftCertificateStatus::Used, GiftCertificateStatus::Blocked);

                if ($delta > 0) {
                    $this->issuing->assertDailyLimit($actor->id, $delta);
                }

                if ($locked->status !== GiftCertificateStatus::Blocked && $locked->hasExpired()) {
                    throw new CertificateException(__('certificates.errors.expired_adjust'));
                }

                $balance = Money::fromRubles($locked->balance) + $delta;

                if ($balance < 0 || ($delta > 0 && $balance > $this->features->maxAmountRubles() * 100)) {
                    throw new CertificateException(__('certificates.errors.adjust_range', ['max' => Money::format($this->features->maxAmountRubles() * 100)]));
                }

                $result = $this->ledger->post($locked->id, CertificateOperation::Adjust, $delta, ['user_id' => $actor->id, 'comment' => $reason]);
                $this->audit->record(AuditAction::CertificateAdjusted, $actor, $result, ['number' => $result->number, 'amount' => Money::toRubles($delta)]);

                return $result;
            });
        }, 3);
    }

    /**
     * GC-26: the balance is written off and the status is final.
     */
    public function void(User $actor, GiftCertificate $certificate, string $reason, int $version): GiftCertificate
    {
        $reason = $this->issuing->reason($reason);

        return $this->change($actor, 'gift_certificates.adjust', $certificate, $version, function (GiftCertificate $locked) use ($actor, $reason): GiftCertificate {
            if ($locked->status === GiftCertificateStatus::Voided) {
                throw new CertificateException(__('certificates.errors.wrong_status'));
            }

            $balance = Money::fromRubles($locked->balance);
            $result = $this->ledger->post($locked->id, CertificateOperation::Voided, -$balance, ['user_id' => $actor->id, 'comment' => $reason],
                fn (GiftCertificate $row) => $row->forceFill(['status' => GiftCertificateStatus::Voided]));
            $this->audit->record(AuditAction::CertificateVoided, $actor, $result, ['number' => $result->number, 'amount' => Money::toRubles($balance)]);

            return $result;
        });
    }

    /**
     * GC-26, GC-07: recipient, wish and the binding to a customer.
     */
    public function updateDetails(User $actor, GiftCertificate $certificate, ?string $name, ?string $email, ?string $message, ?int $customerId, int $version): GiftCertificate
    {
        $this->authorize($actor, 'gift_certificates.update');
        $recipient = $this->recipient($name, $email, $message, $customerId, $certificate->customer_id);

        return $this->change($actor, 'gift_certificates.update', $certificate, $version, function (GiftCertificate $locked) use ($actor, $recipient): GiftCertificate {
            if ($locked->status === GiftCertificateStatus::Voided) {
                throw new CertificateException(__('certificates.errors.wrong_status'));
            }

            $locked->forceFill($recipient + ['version' => $locked->version + 1])->save();
            $this->audit->record(AuditAction::CertificateUpdated, $actor, $locked, ['number' => $locked->number, 'customer_id' => $locked->customer_id]);

            return $locked;
        });
    }

    /**
     * GC-32: the right to reveal; the person who issued the certificate sees it once right after the issue (the caller
     * holds that one-time grant). Every showing, download or letter is written to the journal without the code.
     *
     * @throws AuthorizationException
     */
    public function reveal(User $actor, GiftCertificate $certificate, string $method, bool $justIssued = false): string
    {
        $issuer = $justIssued && $certificate->issued_by_user_id === $actor->id && $this->permissions->allows($actor, 'gift_certificates.create');

        if (! $issuer) {
            $this->authorize($actor, 'gift_certificates.reveal');
        }

        $code = $this->codes->decrypt($certificate);
        $this->audit->record(AuditAction::CertificateCodeRevealed, $actor, $certificate, ['number' => $certificate->number, 'method' => $method]);

        return $code;
    }

    /**
     * GC-31: queues the letter to the recipient. The right to reveal, or the person who has just issued it (the caller
     * holds that one-time grant); not more often than once in ten minutes.
     *
     * @throws AuthorizationException|CertificateException
     */
    public function send(User $actor, GiftCertificate $certificate, bool $justIssued = false): GiftCertificate
    {
        $issuer = $justIssued && $certificate->issued_by_user_id === $actor->id && $this->permissions->allows($actor, 'gift_certificates.create');

        if (! $issuer) {
            $this->authorize($actor, 'gift_certificates.reveal');
        }

        $this->assertEnabled();

        return DB::transaction(function () use ($actor, $certificate): GiftCertificate {
            $locked = $this->ledger->lock($certificate->id);
            $this->assertStatus($locked, GiftCertificateStatus::Active, GiftCertificateStatus::Used);

            if (blank($locked->recipient_email)) {
                throw new CertificateException(__('certificates.errors.no_email'));
            }

            if ($locked->sent_at !== null && $locked->sent_at->gt(now()->subMinutes(self::RESEND_MINUTES))) {
                throw new CertificateException(__('certificates.errors.send_recent', ['minutes' => self::RESEND_MINUTES]));
            }

            $locked->forceFill(['sent_at' => now(), 'sent_email' => $locked->recipient_email])->save();
            $this->audit->record(AuditAction::CertificateCodeRevealed, $actor, $locked, ['number' => $locked->number, 'method' => 'email']);
            SendGiftCertificate::dispatch($locked->id);

            return $locked;
        }, 3);
    }

    /**
     * GC-11: finds a certificate by a typed code for a buyer. One query; a string that cannot be a code makes none.
     */
    public function find(#[\SensitiveParameter] ?string $input, ?Customer $customer = null): CertificateLookup
    {
        $code = $this->codes->normalize($input);
        $unavailable = new CertificateLookup(null, __('certificates.messages.not_found'));

        if ($code === null || ! $this->features->enabled()) {
            return $unavailable;
        }

        $certificate = GiftCertificate::query()->listed()->where('code_hash', $this->codes->hash($code))->first();

        return $certificate === null ? $unavailable : $this->judge($certificate, $customer?->id);
    }

    /**
     * GC-11: whether a certificate that was found may be used by this customer now. A voided, blocked or foreign named
     * one reads exactly as an unknown code; an expired or used one is told apart (the person holds the right code).
     */
    public function judge(GiftCertificate $certificate, ?int $customerId): CertificateLookup
    {
        if (in_array($certificate->status, [GiftCertificateStatus::Voided, GiftCertificateStatus::Blocked], true)
            || ($certificate->customer_id !== null && $certificate->customer_id !== $customerId)) {
            return new CertificateLookup(null, __('certificates.messages.not_found'));
        }

        if ($certificate->status === GiftCertificateStatus::Expired || $certificate->hasExpired()) {
            return new CertificateLookup($certificate, __('certificates.messages.expired', ['date' => $certificate->expires_at?->format('d.m.Y') ?? '']));
        }

        if (Money::fromRubles($certificate->balance) === 0) {
            return new CertificateLookup($certificate, __('certificates.messages.used'));
        }

        return new CertificateLookup($certificate, null);
    }

    /**
     * GC-11, D-343: {@see find()} behind the brute-force guard of a visitor (checkout and balance page share it).
     */
    public function findGuarded(#[\SensitiveParameter] ?string $input, ?Customer $customer, string $ip, string $sessionId): CertificateLookup
    {
        $scope = AttemptScope::certificate();
        $wait = $this->guard->attempt($ip, $sessionId, $scope);

        if ($wait > 0) {
            return new CertificateLookup(null, $this->guard->message($wait, $scope), $wait);
        }

        $lookup = $this->find($input, $customer);

        $lookup->known()
            ? $this->guard->succeeded($ip, $sessionId, $scope)
            : $this->guard->failed($ip, $sessionId, $scope);

        return $lookup;
    }

    /**
     * GC-28: a staff member with `redeem` or `reveal` finds a certificate by its full code, 20 attempts an hour.
     *
     * @throws AuthorizationException|CertificateException
     */
    public function findForStaff(User $actor, #[\SensitiveParameter] ?string $input, string $ip): GiftCertificate
    {
        if (! $this->features->sectionVisible() || ! $this->permissions->allows($actor, 'gift_certificates.view')
            || ! $this->permissions->allowsAny($actor, 'gift_certificates.redeem', 'gift_certificates.reveal')) {
            throw new AuthorizationException;
        }

        $scope = AttemptScope::certificateStaff();
        $wait = $this->guard->attempt($ip, (string) $actor->id, $scope);

        if ($wait > 0) {
            throw new CertificateException($this->guard->message($wait, $scope));
        }

        $code = $this->codes->normalize($input);
        $certificate = $code === null ? null : GiftCertificate::query()->listed()->where('code_hash', $this->codes->hash($code))->first();

        return $certificate ?? throw new CertificateException(__('certificates.messages.not_found'));
    }

    /**
     * D3: what expiries wrote off since the last extension that gave money back (the balance itself, and amounts
     * returned to an expired certificate afterwards). The rows of 0 that only move the term (GC-24) do not count.
     */
    private function burnt(GiftCertificate $certificate): int
    {
        $extended = (int) GiftCertificateTransaction::query()
            ->where('gift_certificate_id', $certificate->id)
            ->where('kind', CertificateOperation::Extend->value)
            ->where('amount', '!=', 0)
            ->max('id');
        $burnt = 0;

        foreach (GiftCertificateTransaction::query()
            ->where('gift_certificate_id', $certificate->id)
            ->where('kind', CertificateOperation::Expire->value)
            ->where('id', '>', $extended)
            ->pluck('amount') as $amount) {
            $burnt -= Money::fromRubles((string) $amount);
        }

        return $burnt;
    }

    /**
     * @param  Closure(GiftCertificate): GiftCertificate  $action
     */
    private function change(User $actor, string $permission, GiftCertificate $certificate, int $version, Closure $action): GiftCertificate
    {
        $this->authorize($actor, $permission);

        return DB::transaction(function () use ($certificate, $version, $action): GiftCertificate {
            $locked = $this->ledger->lock($certificate->id);

            if ($locked->version !== $version) {
                throw new CertificateException(__('certificates.errors.stale'));
            }

            return $action($locked);
        }, 3);
    }

    private function assertStatus(GiftCertificate $certificate, GiftCertificateStatus ...$allowed): void
    {
        if (! in_array($certificate->status, $allowed, true)) {
            throw new CertificateException(__('certificates.errors.wrong_status'));
        }
    }

    private function assertEnabled(): void
    {
        if (! $this->features->enabled()) {
            throw new CertificateException(__('certificates.errors.disabled'));
        }
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }

    /**
     * GC-05: money and a document only for «Оплачен вне сайта», then both are required.
     *
     * @return array{sale_amount: string|null, sale_document: string|null}
     */
    private function sale(IssueData $data): array
    {
        if ($data->basis !== CertificateBasis::PaidOffline) {
            return ['sale_amount' => null, 'sale_document' => null];
        }

        $document = trim((string) $data->saleDocument);

        if ($data->saleAmount === null || $data->saleAmount <= 0 || $data->saleAmount > 999999999999 || $document === '' || mb_strlen($document) > 100) {
            throw new CertificateException(__('certificates.errors.sale_required'));
        }

        return ['sale_amount' => Money::toRubles($data->saleAmount), 'sale_document' => $document];
    }

    /**
     * @return array{recipient_name: string|null, recipient_email: string|null, message: string|null, customer_id: int|null}
     */
    private function recipient(?string $name, ?string $email, ?string $message, ?int $customerId, ?int $currentCustomerId = null): array
    {
        $name = trim((string) $name);
        $email = trim((string) $email);
        $message = trim((string) $message);

        if (mb_strlen($name) > 100 || mb_strlen($message) > 500 || ($email !== '' && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false))) {
            throw new CertificateException(__('certificates.errors.recipient'));
        }

        if ($customerId !== null && $customerId !== $currentCustomerId && ! Customer::query()->whereKey($customerId)->whereNull('anonymized_at')->exists()) {
            throw new CertificateException(__('certificates.errors.customer'));
        }

        return [
            'recipient_name' => $name === '' ? null : $name,
            'recipient_email' => $email === '' ? null : $email,
            'message' => $message === '' ? null : $message,
            'customer_id' => $customerId,
        ];
    }
}
