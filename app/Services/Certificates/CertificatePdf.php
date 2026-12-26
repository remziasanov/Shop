<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Models\GiftCertificate;
use App\Services\Themes\ActiveTheme;
use App\Settings\GeneralSettings;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Barryvdh\DomPDF\PDF;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * GC-30: the printable certificate, one A5 landscape page each, with dompdf. Colours and corner radius are the tokens
 * of the saved theme written into the styles (dompdf knows no CSS variables); the font is the Cyrillic DejaVu of the
 * order documents. The document holds the codes: it is built on demand and never stored except as a batch export.
 */
final class CertificatePdf
{
    private const LOGO_HEIGHT = 120;

    public function __construct(
        private readonly ActiveTheme $theme,
        private readonly GeneralSettings $general,
        private readonly LoyaltySettings $settings,
        private readonly CertificateCode $codes,
        private readonly CertificateFeatures $features,
    ) {}

    /**
     * @param  iterable<array{certificate: GiftCertificate, code: string}>  $pages
     */
    public function render(#[\SensitiveParameter] iterable $pages): string
    {
        $theme = $this->theme->saved();
        $cards = [];

        foreach ($pages as $page) {
            $certificate = $page['certificate'];
            $cards[] = [
                'number' => $certificate->number,
                // The nominal of the issue, not the current balance.
                'amount' => Money::format(Money::fromRubles($certificate->initial_amount)),
                'code' => $this->codes->format($page['code']),
                'expires' => $certificate->expires_at?->format('d.m.Y'),
                'recipient' => $certificate->recipient_name,
                'message' => $certificate->message,
            ];
        }

        $html = view('pdf.certificate', [
            'cards' => $cards,
            'colors' => $theme->colors,
            'radius' => $theme->shape['radius'],
            'shop' => $this->general->shop_name,
            'logo' => $this->logo(),
            'site' => (string) config('app.url'),
            'checkUrl' => $this->features->balancePage() ? url('/gift-card') : null,
            'terms' => trim($this->settings->certificate_terms),
        ])->render();

        File::ensureDirectoryExists((string) config('dompdf.options.font_dir'));
        File::ensureDirectoryExists((string) config('dompdf.options.temp_dir'));

        /** @var PDF $pdf */
        $pdf = app('dompdf.wrapper');
        // GC-30: subsetting the fonts costs about 10 MB of peak memory; the whole fonts add under 1 MB to the file.
        $pdf->setOption('isFontSubsettingEnabled', false);
        $pdf->loadHTML($html)->setPaper('a5', 'landscape');

        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $output = (string) $dompdf->output(['compress' => 1]);

        // The frame tree is full of reference cycles: free it now, or the next job of the same worker pays for it.
        unset($dompdf, $pdf, $html, $cards);
        gc_collect_cycles();

        return $output;
    }

    private function logo(): ?string
    {
        if (! filled($this->general->logo)) {
            return null;
        }

        try {
            $storage = Storage::disk('public');

            if (! $storage->exists($this->general->logo)) {
                return null;
            }

            $image = (new ImageManager(new Driver))->read((string) $storage->get($this->general->logo));
            $image->scaleDown(height: self::LOGO_HEIGHT);

            return 'data:image/png;base64,'.base64_encode((string) $image->toPng());
        } catch (Throwable) {
            return null;
        }
    }
}
