<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\CertificateBasis;
use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Models\GiftCertificate;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * GC-33, D-356: the certificate block of «Обязательства», from the journal grouped by the (kind, created_at) index —
 * no daily aggregates. Four queries whatever the number of certificates. Money is integer kopecks.
 */
final class CertificateLiabilities
{
    /**
     * @return array{
     *     issued: array{count: int, amount: int, basis: list<array{label: string, count: int, amount: int}>},
     *     redeemed: int, returned: int, expired: int, adjusted: int,
     *     outstanding: array{count: int, amount: int},
     *     voided: int
     * }
     */
    public function for(ReportPeriod $period): array
    {
        $from = $period->from->startOfDay()->format('Y-m-d H:i:s');
        $until = $period->to->addDay()->startOfDay()->format('Y-m-d H:i:s');
        $sums = [];

        foreach (DB::table('gift_certificate_transactions')
            ->whereIn('kind', array_map(fn (CertificateOperation $kind): string => $kind->value, CertificateOperation::cases()))
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->groupBy('kind')
            ->selectRaw('kind, sum(amount) as amount')
            ->get() as $row) {
            $sums[$row->kind] = $this->money($row->amount);
        }

        $sum = fn (CertificateOperation ...$kinds): int => array_sum(array_map(fn (CertificateOperation $kind): int => $sums[$kind->value] ?? 0, $kinds));
        $basis = [];
        $count = 0;
        $amount = 0;

        foreach (DB::table('gift_certificate_transactions as operations')
            ->join('gift_certificates as certificates', 'certificates.id', '=', 'operations.gift_certificate_id')
            ->where('operations.kind', CertificateOperation::Issue->value)
            ->where('operations.created_at', '>=', $from)->where('operations.created_at', '<', $until)
            ->groupBy('certificates.basis')
            ->orderBy('certificates.basis')
            ->selectRaw('certificates.basis as basis, count(*) as total, sum(operations.amount) as amount')
            ->get() as $row) {
            $basis[] = ['label' => CertificateBasis::tryFrom((string) $row->basis)?->label() ?? (string) $row->basis, 'count' => (int) $row->total, 'amount' => $this->money($row->amount)];
            $count += (int) $row->total;
            $amount += $this->money($row->amount);
        }

        $outstanding = GiftCertificate::query()->owed()->toBase()->selectRaw('count(*) as total, sum(balance) as amount')->first();

        // GC-21, GC-33: money returned to a voided certificate is not owed; it is shown apart.
        $voided = DB::table('gift_certificates')->where('status', GiftCertificateStatus::Voided->value)->sum('balance');

        return [
            'issued' => ['count' => $count, 'amount' => $amount, 'basis' => $basis],
            'redeemed' => -$sum(CertificateOperation::Redeem),
            'returned' => $sum(CertificateOperation::Restore, CertificateOperation::Refund),
            // An extension gives back what an expiry burnt.
            'expired' => -$sum(CertificateOperation::Expire, CertificateOperation::Extend),
            'adjusted' => $sum(CertificateOperation::Adjust, CertificateOperation::Voided),
            'outstanding' => ['count' => (int) ($outstanding->total ?? 0), 'amount' => $this->money($outstanding->amount ?? null)],
            'voided' => $this->money($voided),
        ];
    }

    private function money(mixed $value): int
    {
        // SQLite sums decimals as floats, MySQL as strings.
        return $value === null ? 0 : Money::fromRubles(number_format((float) $value, 2, '.', ''));
    }
}
