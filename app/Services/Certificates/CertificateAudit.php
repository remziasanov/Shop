<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Enums\StockDocumentStatus;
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
     * money put back (`redeem`, `restore`, `refund`; an undone return is a `redeem`), the amount is within GC-15 and the
     * posted returns agree with the journal.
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
        // NF-152: what the posted returns put back = the refunds of the journal less the undone ones.
        $returned = DB::table('order_returns')->whereIn('order_id', $orderIds)->where('status', StockDocumentStatus::Posted->value)
            ->groupBy('order_id')->selectRaw('order_id, sum(certificate_refund) as amount')->pluck('amount', 'order_id');
        $refunds = DB::table('gift_certificate_transactions')->whereIn('order_id', $orderIds)
            // Both kinds name their return.
            ->whereNotNull('order_return_id')->whereIn('kind', [CertificateOperation::Refund->value, CertificateOperation::Redeem->value])
            ->groupBy('order_id')->selectRaw('order_id, sum(amount) as amount')->pluck('amount', 'order_id');
        // SQLite sums decimals as floats, MySQL as strings.
        $money = fn (mixed $value): int => Money::fromRubles(number_format((float) $value, 2, '.', ''));
        $broken = [];

        foreach (DB::table('orders')->whereIn('id', $orderIds)->orderBy('id')->get(['id', 'number', 'certificate_amount', 'total', 'returned_amount']) as $order) {
            $journal = $money($sums[$order->id] ?? 0);
            $amount = Money::fromRubles((string) $order->certificate_amount);
            // GC-15: never more than what the order still costs.
            $within = $amount >= 0 && $amount <= max(0, $money($order->total) - $money($order->returned_amount));

            if (-$journal !== $amount || ! $within || $money($returned[$order->id] ?? 0) !== $money($refunds[$order->id] ?? 0)) {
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
