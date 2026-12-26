<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\GiftCertificate;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificatePdf;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * GC-30: the files of a batch. Both hold the codes (they are what gets printed and handed out): only the author and the
 * holders of `gift_certificates.reveal` may make and download them, and they live 24 hours. A PDF holds at most 25
 * certificates (`offset` picks the part), the table holds the whole batch.
 *
 * @phpstan-type Params array{batch_id?: int, offset?: int}
 */
final class CertificateBatchExporter
{
    /** Measured in a `queue:work` worker (D-342): a job of 25 pages peaks at about 93 MB, one of 50 at about 108 MB. */
    public const PDF_PAGES = 25;

    public const CHUNK = 200;

    public function __construct(
        private readonly CertificateCode $codes,
        private readonly CertificatePdf $pdf,
    ) {}

    /**
     * @param  Params  $params
     */
    public function pdfCount(array $params): int
    {
        return max(0, min(self::PDF_PAGES, $this->count($params) - (int) ($params['offset'] ?? 0)));
    }

    /**
     * @param  Params  $params
     */
    public function count(array $params): int
    {
        return GiftCertificate::query()->where('batch_id', (int) ($params['batch_id'] ?? 0))->count();
    }

    /**
     * @param  Params  $params
     */
    public function exportPdf(array $params, string $path): int
    {
        /** @var Collection<int, GiftCertificate> $certificates */
        $certificates = GiftCertificate::query()->listed()->addSelect('gift_certificates.code_encrypted')
            ->where('batch_id', (int) ($params['batch_id'] ?? 0))
            ->orderBy('id')
            ->offset((int) ($params['offset'] ?? 0))
            ->limit(self::PDF_PAGES)
            ->get();

        file_put_contents($path, $this->pdf->render($certificates->map(
            fn (GiftCertificate $certificate): array => ['certificate' => $certificate, 'code' => $this->codes->decrypt($certificate)],
        ), batch: true));

        return $certificates->count();
    }

    /**
     * @param  Params  $params
     */
    public function exportTable(array $params, string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            $book->sheet(__('certificates.export.sheet'), [1 => 14, 2 => 24, 3 => 14, 4 => 16]);
            $book->header(array_map(fn (string $key): string => __('certificates.export.columns.'.$key), ['number', 'full_code', 'initial', 'expires']));

            GiftCertificate::query()->listed()->addSelect('gift_certificates.code_encrypted')
                ->where('batch_id', (int) ($params['batch_id'] ?? 0))
                ->chunkById(self::CHUNK, function ($certificates) use ($book, &$rows): void {
                    foreach ($certificates as $certificate) {
                        $book->row([
                            $certificate->number,
                            $this->codes->format($this->codes->decrypt($certificate)),
                            $book->money(Money::fromRubles($certificate->initial_amount)),
                            $certificate->expires_at?->format('d.m.Y'),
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
