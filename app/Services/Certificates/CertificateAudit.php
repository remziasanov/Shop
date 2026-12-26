<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateTransaction;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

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
     * Numbers of the orders among the ids whose `certificate_amount` is not what the journal says: the debits less the
     * money put back (`redeem`, `restore`, `refund`; an undone return is a `redeem`). Two queries.
     *
     * @param  list<int>  $orderIds
     * @return list<string>
     */
    public function brokenOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $sums = DB::table('gift_certificate_transactions')
            ->whereIn('order_id', $orderIds)
            ->whereIn('kind', [CertificateOperation::Redeem->value, CertificateOperation::Restore->value, CertificateOperation::Refund->value])
            ->groupBy('order_id')
            ->selectRaw('order_id, sum(amount) as amount')
            ->pluck('amount', 'order_id');
        $broken = [];

        foreach (DB::table('orders')->whereIn('id', $orderIds)->orderBy('id')->get(['id', 'number', 'certificate_amount']) as $order) {
            // SQLite sums decimals as floats, MySQL as strings.
            $journal = Money::fromRubles(number_format((float) ($sums[$order->id] ?? 0), 2, '.', ''));

            if (-$journal !== Money::fromRubles((string) $order->certificate_amount)) {
                $broken[] = (string) $order->number;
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

    /**
     * {@see brokenOrders()} over every order paid with a certificate, in chunks.
     *
     * @return list<string>
     */
    public function allOrders(): array
    {
        $orders = [];

        DB::table('orders')->select('id')->whereNotNull('gift_certificate_id')->chunkById(self::CHUNK, function ($chunk) use (&$orders): void {
            array_push($orders, ...$this->brokenOrders($chunk->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()));
        });

        return $orders;
    }
}
