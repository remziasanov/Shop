<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Models\GiftCertificate;
use App\Services\Themes\ActiveTheme;
use App\Settings\GeneralSettings;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Barryvdh\DomPDF\PDF;
use Dompdf\FontMetrics;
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

    private const LOGO_WIDTH = 480;

    /** The logo is repeated on every page of a batch: a heavier picture is turned into a JPEG, or left out. */
    public const LOGO_MAX_BYTES = 40 * 1024;

    private const FONT = 'DejaVu Sans';

    /** The width of a line of text inside the card, points (A5 landscape less margins and padding, with a reserve). */
    private const TEXT_WIDTH = 505.0;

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
    public function render(#[\SensitiveParameter] iterable $pages, bool $batch = false): string
    {
        /** @var PDF $pdf */
        $pdf = app('dompdf.wrapper');
        File::ensureDirectoryExists((string) config('dompdf.options.font_dir'));
        File::ensureDirectoryExists((string) config('dompdf.options.temp_dir'));
        $metrics = $pdf->getDomPDF()->getFontMetrics();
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
                // GC-30: one certificate is one page. Every text has a room of its own: it shrinks, then it is cut.
                'recipient' => $certificate->recipient_name === null ? null
                    : $this->fit($metrics, __('certificates.pdf.recipient', ['name' => $certificate->recipient_name]), [8.5, 7.5], 2),
                'message' => $certificate->message === null ? null : $this->fit($metrics, $certificate->message, [8.5, 7.5], 5),
            ];
        }

        $html = view('pdf.certificate', [
            'cards' => $cards,
            'colors' => $theme->colors,
            'radius' => $theme->shape['radius'],
            'shop' => $this->fit($metrics, (string) $this->general->shop_name, [11.0, 9.0], 1, 260.0),
            'logo' => $this->logo($theme->colors['surface']),
            'site' => (string) config('app.url'),
            'checkUrl' => $this->features->balancePage() ? url('/gift-card') : null,
            'terms' => trim($this->settings->certificate_terms) === '' ? null
                : $this->fit($metrics, trim($this->settings->certificate_terms), [6.5, 6.0, 5.5], 9),
        ])->render();

        // GC-30: subsetting the fonts costs about 10 MB of peak memory in a batch; the whole fonts add under 1 MB to its
        // file. A single certificate (the download and the letter) stays subsetted and small.
        $pdf->setOption('isFontSubsettingEnabled', ! $batch);
        $pdf->loadHTML($html)->setPaper('a5', 'landscape');

        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $output = (string) $dompdf->output(['compress' => 1]);

        // The frame tree is full of reference cycles: free it now, or the next job of the same worker pays for it.
        unset($dompdf, $pdf, $metrics, $html, $cards);
        gc_collect_cycles();

        return $output;
    }

    /**
     * The text as lines that fit its room: at the largest of the sizes at which it takes at most `$lines` lines, else cut
     * with an ellipsis at the smallest. Repeated empty lines are dropped.
     *
     * @param  non-empty-list<float>  $sizes  points, largest first
     * @return array{size: float, lines: list<string>}
     */
    private function fit(FontMetrics $metrics, string $text, array $sizes, int $lines, float $width = self::TEXT_WIDTH): array
    {
        $font = (string) $metrics->getFont(self::FONT, 'normal');

        foreach ($sizes as $size) {
            $wrapped = $this->wrap($metrics, $font, $text, $size, $width, $lines + 1);

            if (count($wrapped) <= $lines) {
                return ['size' => $size, 'lines' => $wrapped];
            }
        }

        $size = $sizes[count($sizes) - 1];
        $wrapped = array_slice($this->wrap($metrics, $font, $text, $size, $width, $lines + 1), 0, $lines);
        $last = $wrapped[$lines - 1];

        while ($last !== '' && $metrics->getTextWidth($last.'…', $font, $size) > $width) {
            $last = mb_substr($last, 0, -1);
        }

        $wrapped[$lines - 1] = $last.'…';

        return ['size' => $size, 'lines' => $wrapped];
    }

    /**
     * Greedy word wrap, at most `$limit` lines; a word wider than a line is broken.
     *
     * @return list<string>
     */
    private function wrap(FontMetrics $metrics, string $font, string $text, float $size, float $width, int $limit): array
    {
        $result = [];

        foreach (preg_split('/\R+/u', trim($text)) ?: [] as $paragraph) {
            $line = '';

            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;

                if ($metrics->getTextWidth($candidate, $font, $size) <= $width) {
                    $line = $candidate;

                    continue;
                }

                if ($line !== '') {
                    $result[] = $line;
                }

                while ($metrics->getTextWidth($word, $font, $size) > $width) {
                    $take = mb_strlen($word) - 1;

                    while ($take > 1 && $metrics->getTextWidth(mb_substr($word, 0, $take), $font, $size) > $width) {
                        $take--;
                    }

                    $result[] = mb_substr($word, 0, $take);
                    $word = mb_substr($word, $take);

                    if (count($result) >= $limit) {
                        return $result;
                    }
                }

                $line = $word;
            }

            if ($line !== '') {
                $result[] = $line;
            }

            if (count($result) >= $limit) {
                return array_slice($result, 0, $limit);
            }
        }

        return $result;
    }

    /**
     * The logo as a data URI, small enough to be repeated on every page (GC-30): scaled down; a heavy picture becomes a
     * JPEG on the surface colour of the theme; one still too heavy is left out.
     */
    private function logo(string $background): ?string
    {
        if (! filled($this->general->logo)) {
            return null;
        }

        try {
            $storage = Storage::disk('public');

            if (! $storage->exists($this->general->logo)) {
                return null;
            }

            $manager = new ImageManager(new Driver);
            $image = $manager->read((string) $storage->get($this->general->logo));
            $image->scaleDown(width: self::LOGO_WIDTH, height: self::LOGO_HEIGHT);
            $png = (string) $image->toPng();

            if (strlen($png) <= self::LOGO_MAX_BYTES) {
                return 'data:image/png;base64,'.base64_encode($png);
            }

            $jpeg = (string) $manager->create($image->width(), $image->height())->fill($background)->place($image)->toJpeg(80);

            return strlen($jpeg) <= self::LOGO_MAX_BYTES ? 'data:image/jpeg;base64,'.base64_encode($jpeg) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
