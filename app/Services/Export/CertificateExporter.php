<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\GiftCertificate;
use App\Support\Money;

/**
 * GC-34: the list of certificates to .xlsx — the columns of the list and the last four characters, never a code.
 */
final class CertificateExporter
{
    public const CHUNK = 500;

    private const COLUMNS = ['number', 'code', 'initial', 'balance', 'status', 'expires', 'basis', 'holder', 'email', 'batch', 'issued_by', 'issued_at', 'used_at'];

    public function count(): int
    {
        return GiftCertificate::query()->count();
    }

    public function export(string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            $book->sheet(__('certificates.export.sheet'), [1 => 14, 2 => 12, 3 => 14, 4 => 14, 5 => 14, 6 => 14, 7 => 24, 8 => 26, 9 => 26, 10 => 22, 11 => 22, 12 => 18, 13 => 18]);
            $book->header(array_map(fn (string $key): string => __('certificates.export.columns.'.$key), self::COLUMNS));

            GiftCertificate::query()->listed()
                ->with(['batch:id,name', 'issuer:id,name', 'customer:id,name'])
                ->chunkById(self::CHUNK, function ($certificates) use ($book, &$rows): void {
                    foreach ($certificates as $certificate) {
                        $book->row([
                            $certificate->number,
                            $certificate->maskedCode(),
                            $book->money(Money::fromRubles($certificate->initial_amount)),
                            $book->money(Money::fromRubles($certificate->balance)),
                            $certificate->status->label(),
                            $certificate->expires_at?->format('d.m.Y'),
                            $certificate->basis->label(),
                            $certificate->customer !== null ? $certificate->customer->name : $certificate->recipient_name,
                            $certificate->recipient_email,
                            $certificate->batch?->name,
                            $certificate->issuer?->name,
                            $certificate->created_at?->format('d.m.Y H:i'),
                            $certificate->last_used_at?->format('d.m.Y H:i'),
                        ]);
                        $rows++;
                    }
                });
        } finally {
            $book->close();
        }

        return $rows;
    }
}
