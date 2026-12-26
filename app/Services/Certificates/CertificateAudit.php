<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\GiftCertificateStatus;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateTransaction;
use App\Support\Money;

/**
 * NF-152: the invariants of certificates (read only) for `shop:loyalty --audit` and `shop:doctor`.
 */
final class CertificateAudit
{
    private const CHUNK = 500;

    /**
     * Numbers of the certificates among the ids whose balance, journal or status disagree.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    public function broken(array $ids): array
    {
        $rows = GiftCertificateTransaction::query()->whereIn('gift_certificate_id', $ids)->orderBy('id')
            ->get(['gift_certificate_id', 'amount', 'balance_after'])->groupBy('gift_certificate_id');
        $broken = [];

        foreach (GiftCertificate::query()->whereKey($ids)->orderBy('id')->get(['id', 'number', 'balance', 'status']) as $certificate) {
            $sum = 0;
            $ok = true;

            foreach ($rows->get($certificate->id, collect()) as $row) {
                $sum += Money::fromRubles($row->amount);
                $ok = $ok && $sum === Money::fromRubles($row->balance_after) && $sum >= 0;
            }

            $balance = Money::fromRubles($certificate->balance);
            $statusOk = match ($certificate->status) {
                GiftCertificateStatus::Active => $balance > 0,
                GiftCertificateStatus::Used, GiftCertificateStatus::Expired => $balance === 0,
                // Money may still come back to a voided one (GC-21); a blocked one keeps its balance.
                GiftCertificateStatus::Voided, GiftCertificateStatus::Blocked => true,
            };

            if (! $ok || $sum !== $balance || ! $statusOk) {
                $broken[] = $certificate->number;
            }
        }

        return $broken;
    }

    /**
     * Every certificate, in chunks.
     *
     * @return array{checked: int, broken: list<string>}
     */
    public function all(): array
    {
        $checked = 0;
        $broken = [];

        GiftCertificate::query()->select('id')->chunkById(self::CHUNK, function ($chunk) use (&$checked, &$broken): void {
            $ids = $chunk->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $checked += count($ids);
            array_push($broken, ...$this->broken($ids));
        });

        return ['checked' => $checked, 'broken' => $broken];
    }
}
