<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Models\GiftCertificate;
use App\Support\Money;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;

/**
 * GC-25, NF-150: certificates past their term burn their balance, in batches within a time budget, resuming where the
 * previous run stopped. Nothing, not even a query, while the feature is off or was never used.
 */
final class CertificateExpiry
{
    public const CURSOR_KEY = 'loyalty.certificates.cursor';

    public const BATCH = 200;

    public const BUDGET_SECONDS = 20;

    public function __construct(
        private readonly CertificateFeatures $features,
        private readonly CertificateLedger $ledger,
        private readonly Repository $cache,
    ) {}

    /**
     * @return array{enabled: bool, expired: int}
     */
    public function run(?float $deadline = null): array
    {
        if (! $this->features->enabled() || ! $this->features->used()) {
            return ['enabled' => false, 'expired' => 0];
        }

        $deadline ??= microtime(true) + self::BUDGET_SECONDS;
        $cursor = (int) $this->cache->get(self::CURSOR_KEY, 0);
        $expired = 0;

        do {
            $ids = GiftCertificate::query()
                ->whereIn('status', [GiftCertificateStatus::Active->value, GiftCertificateStatus::Used->value])
                ->where('expires_at', '<', now())
                ->where('id', '>', $cursor)
                ->orderBy('id')
                ->limit(self::BATCH)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            foreach ($ids as $id) {
                $expired += $this->expire($id) ? 1 : 0;
                $cursor = $id;

                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }

            // The end of the list: the next run starts over.
            if (count($ids) < self::BATCH) {
                $cursor = 0;

                break;
            }
        } while (microtime(true) < $deadline);

        $this->cache->forever(self::CURSOR_KEY, $cursor);

        return ['enabled' => true, 'expired' => $expired];
    }

    private function expire(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $locked = $this->ledger->lock($id);

            // Checked again under the lock: extended, blocked or spent in the meantime.
            if (! $locked->hasExpired() || ! in_array($locked->status, [GiftCertificateStatus::Active, GiftCertificateStatus::Used], true)) {
                return false;
            }

            $balance = Money::fromRubles($locked->balance);

            // A used one has nothing to write off: the state alone changes.
            if ($balance === 0) {
                $locked->forceFill(['status' => GiftCertificateStatus::Expired, 'version' => $locked->version + 1])->save();

                return true;
            }

            $this->ledger->post($id, CertificateOperation::Expire, -$balance, [], fn (GiftCertificate $row) => $row->forceFill(['status' => GiftCertificateStatus::Expired]));

            return true;
        }, 3);
    }
}
