<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Models\StockReceipt;
use App\Services\Export\NumberToWordsRu;
use App\Settings\GeneralSettings;
use App\Settings\LegalSettings;
use App\Support\Money;
use Barryvdh\DomPDF\PDF;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * PDF documents of the warehouse with dompdf, built like the order documents: the bundled font with Cyrillic, images as
 * data URIs, no scripts or remote resources (config/dompdf.php). The file is not stored.
 */
final class WarehousePdfRenderer
{
    private const FONT = 'DejaVu Sans';

    /** Rows of one table: dompdf slows down badly on a single table of hundreds of rows. */
    private const TABLE_ROWS = 40;

    public function __construct(
        private readonly GeneralSettings $general,
        private readonly LegalSettings $legal,
    ) {}

    /**
     * «Приходная накладная» of a receipt (RC-11).
     */
    public function receipt(StockReceipt $receipt): string
    {
        $items = $receipt->items()->get();
        $total = Money::fromRubles($receipt->total);

        $html = view('pdf.receipt', [
            'general' => $this->general,
            'legal' => $this->legal,
            'logo' => $this->logo(),
            'receipt' => $receipt,
            'title' => __('receiving.pdf.title', ['number' => $receipt->number, 'date' => ($receipt->posted_at ?? $receipt->created_at)?->format('d.m.Y') ?? '']),
            'chunks' => $items->chunk(self::TABLE_ROWS),
            'money' => fn (?string $value): string => $value === null ? '—' : Money::format(Money::fromRubles($value)),
            'totalInWords' => (new NumberToWordsRu)->rubles($total),
        ])->render();

        return $this->toPdf($html);
    }

    private function toPdf(string $html): string
    {
        File::ensureDirectoryExists((string) config('dompdf.options.font_dir'));
        File::ensureDirectoryExists((string) config('dompdf.options.temp_dir'));

        /** @var PDF $pdf */
        $pdf = app('dompdf.wrapper');
        $pdf->loadHTML($html)->setPaper('a4');

        $dompdf = $pdf->getDomPDF();
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont(self::FONT, 'normal');
        $label = __('pdf.history.page', ['page' => '{PAGE_NUM}', 'pages' => '{PAGE_COUNT}']);
        $width = $dompdf->getFontMetrics()->getTextWidth(__('pdf.history.page', ['page' => '00', 'pages' => '00']), $font, 7);
        $canvas->page_text($canvas->get_width() - 36 - $width, $canvas->get_height() - 32, $label, $font, 7, [0.35, 0.35, 0.35]);

        return (string) $dompdf->output(['compress' => 1]);
    }

    private function logo(): ?string
    {
        $path = $this->general->logo;

        if (! filled($path)) {
            return null;
        }

        try {
            $storage = Storage::disk('public');

            if (! $storage->exists($path)) {
                return null;
            }

            $image = (new ImageManager(new Driver))->read((string) $storage->get($path));
            $image->scaleDown(height: 140);

            return 'data:image/png;base64,'.base64_encode((string) $image->toPng());
        } catch (Throwable) {
            return null;
        }
    }
}
