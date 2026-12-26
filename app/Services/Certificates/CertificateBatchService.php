<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\AuditAction;
use App\Enums\CertificateBasis;
use App\Enums\CertificateBatchStatus;
use App\Exceptions\CertificateException;
use App\Jobs\GenerateCertificateBatch;
use App\Models\GiftCertificateBatch;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * GC-06: a batch of 2–500 equal certificates. The daily limit is checked for the whole batch before the job is queued;
 * the job ({@see GenerateCertificateBatch}) creates them by 100 in a transaction each.
 */
final class CertificateBatchService
{
    public const MIN_COUNT = 2;

    public const MAX_COUNT = 500;

    public const CHUNK = 100;

    /** A batch that has not moved for this long lost its worker. */
    public const STUCK_AFTER_MINUTES = 10;

    public function __construct(
        private readonly CertificateFeatures $features,
        private readonly CertificateIssuing $issuing,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  int  $amount  kopecks of one certificate
     *
     * @throws AuthorizationException|CertificateException
     */
    public function create(User $actor, string $name, int $count, int $amount, ?CarbonInterface $expiresAt, CertificateBasis $basis, string $reason): GiftCertificateBatch
    {
        $this->authorize($actor);

        if (! $this->features->enabled()) {
            throw new CertificateException(__('certificates.errors.disabled'));
        }

        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 150) {
            throw new CertificateException(__('certificates.errors.batch_name'));
        }

        if ($count < self::MIN_COUNT || $count > self::MAX_COUNT) {
            throw new CertificateException(__('certificates.errors.batch_count', ['min' => self::MIN_COUNT, 'max' => self::MAX_COUNT]));
        }

        // Each certificate paid offline has its own money and document (GC-05): not for a batch.
        if ($basis === CertificateBasis::PaidOffline) {
            throw new CertificateException(__('certificates.errors.batch_paid_offline'));
        }

        $this->issuing->assertAmount($amount);
        $reason = $this->issuing->reason($reason);
        $expires = $this->issuing->expiry($expiresAt);

        return DB::transaction(function () use ($actor, $name, $count, $amount, $expires, $basis, $reason): GiftCertificateBatch {
            $this->issuing->lockIssuing();
            $this->issuing->assertDailyLimit($actor->id, $count * $amount);

            $batch = GiftCertificateBatch::query()->create([
                'name' => $name,
                'count' => $count,
                'amount' => Money::toRubles($amount),
                'expires_at' => $expires,
                'basis' => $basis,
                'reason' => $reason,
                'status' => CertificateBatchStatus::Pending,
                'issued' => 0,
                'issued_by_user_id' => $actor->id,
            ]);

            $this->audit->record(AuditAction::CertificateBatchIssued, $actor, $batch, [
                'batch_id' => $batch->id, 'count' => $count, 'amount' => $batch->amount, 'basis' => $basis->value,
            ]);

            GenerateCertificateBatch::dispatch($batch->id)->afterCommit();

            return $batch;
        }, 3);
    }

    /**
     * Creates chunks until the batch is complete or the deadline has passed; safe to run again at any time.
     *
     * @return bool whether there is nothing left to do
     */
    public function run(int $batchId, ?float $deadline = null): bool
    {
        do {
            $done = $this->chunk($batchId);
        } while (! $done && ($deadline === null || microtime(true) < $deadline));

        return $done;
    }

    public function canResume(GiftCertificateBatch $batch): bool
    {
        if ($batch->issued >= $batch->count) {
            return false;
        }

        if ($batch->status === CertificateBatchStatus::Failed) {
            return true;
        }

        return $batch->status !== CertificateBatchStatus::Done
            && $batch->updated_at !== null
            && $batch->updated_at->lte(now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }

    public function resume(User $actor, GiftCertificateBatch $batch): bool
    {
        $this->authorize($actor);

        if (! $this->features->enabled()) {
            throw new CertificateException(__('certificates.errors.disabled'));
        }

        return DB::transaction(function () use ($batch): bool {
            $this->issuing->lockIssuing();
            $locked = GiftCertificateBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            if (! $this->canResume($locked)) {
                return false;
            }

            $locked->forceFill(['status' => CertificateBatchStatus::Pending, 'updated_at' => now()])->save();

            if ($locked->issued_by_user_id !== null) {
                $this->issuing->assertDailyLimit($locked->issued_by_user_id, 0);
            }

            GenerateCertificateBatch::dispatch($locked->id)->afterCommit();

            return true;
        }, 3);
    }

    private function chunk(int $batchId): bool
    {
        return DB::transaction(function () use ($batchId): bool {
            // The sequence before the batch, as in create() and resume().
            $this->issuing->lockIssuing();
            $batch = GiftCertificateBatch::query()->whereKey($batchId)->lockForUpdate()->first();

            if ($batch === null || $batch->status === CertificateBatchStatus::Done) {
                return true;
            }

            $author = $batch->issuer;

            // Switched off, or the author is gone or has lost the right: nothing more is issued (GC-01, NF-149).
            if (! $this->features->enabled() || $author === null || ! $this->permissions->allows($author, 'gift_certificates.create')) {
                $batch->forceFill(['status' => CertificateBatchStatus::Failed])->save();

                return true;
            }

            $want = max(0, min(self::CHUNK, $batch->count - $batch->issued));

            for ($i = 0; $i < $want; $i++) {
                $this->issuing->create(Money::fromRubles($batch->amount), $batch->basis, $batch->reason, $batch->expires_at, $author->id, ['batch_id' => $batch->id]);
            }

            if ($want > 0) {
                $this->features->markUsed();
            }

            $issued = $batch->issued + $want;
            $batch->forceFill([
                'issued' => $issued,
                'status' => $issued >= $batch->count ? CertificateBatchStatus::Done : CertificateBatchStatus::Running,
                'updated_at' => now(),
            ])->save();

            return $issued >= $batch->count;
        }, 3);
    }

    private function authorize(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'gift_certificates.create')) {
            throw new AuthorizationException;
        }
    }
}
