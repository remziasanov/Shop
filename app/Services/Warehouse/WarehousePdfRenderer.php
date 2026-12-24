<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\StockDocumentStatus;
use App\Models\StockReceipt;
use App\Services\Export\NumberToWordsRu;
use App\Settings\GeneralSettings;
use App\Settings\LegalSettings;
use App\Support\Money;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * PDF documents of the warehouse. They are drawn straight on the canvas of dompdf, without HTML: the layout engine
 * keeps an object per element and needs about 140 MB for 500 lines, more than the 128 MB of the hosting. Drawing keeps
 * only the page streams. The font (with Cyrillic and «₽»), its cache and the paper are those of the order documents
 * (config/dompdf.php). The file is not stored.
 */
final class WarehousePdfRenderer
{
    private const FONT = 'DejaVu Sans';

    private const LEFT = 36.0;

    private const TOP = 42.0;

    private const BOTTOM = 52.0;

    private const SIZE = 8.5;

    private const LINE = 11.0;

    private const PAD = 3.5;

    private const INK = [0.07, 0.07, 0.07];

    private const MUTED = [0.33, 0.33, 0.33];

    private const RULE = [0.53, 0.53, 0.53];

    private const HEAD_FILL = [0.93, 0.93, 0.93];

    /** Columns of the table: key => [width, aligned right]; the name takes what is left. */
    private const COLUMNS = ['n' => [24.0, false], 'sku' => [82.0, false], 'name' => [0.0, false], 'qty' => [48.0, true], 'price' => [82.0, true], 'sum' => [90.0, true]];

    private Canvas $canvas;

    private FontMetrics $metrics;

    private string $regular = '';

    private string $bold = '';

    private float $width = 0.0;

    private float $height = 0.0;

    private float $y = 0.0;

    /** @var array<string, array<string, float>> width of a character by font and size */
    private array $charWidths = [];

    public function __construct(
        private readonly GeneralSettings $general,
        private readonly LegalSettings $legal,
    ) {}

    /**
     * «Приходная накладная» of a receipt (RC-11).
     */
    public function receipt(StockReceipt $receipt): string
    {
        $dompdf = $this->open();
        $title = __('receiving.pdf.title', ['number' => $receipt->number, 'date' => ($receipt->posted_at ?? $receipt->created_at)?->format('d.m.Y') ?? '']);
        $dompdf->getCanvas()->add_info('Title', $title);

        $this->header();
        $this->space(12);
        $this->paragraph($title, $this->bold, 14.0, 18.0);
        $this->space(4);
        $this->parties($receipt);
        $this->space(8);
        $this->table($receipt);
        $this->totals($receipt);
        $this->signatures();
        $this->pageNumbers();

        return (string) $this->canvas->output(['compress' => 1]);
    }

    private function open(): Dompdf
    {
        File::ensureDirectoryExists((string) config('dompdf.options.font_dir'));
        File::ensureDirectoryExists((string) config('dompdf.options.temp_dir'));

        $dompdf = new Dompdf((array) config('dompdf.options'));
        $dompdf->setPaper('a4');
        $this->canvas = $dompdf->getCanvas();
        $this->metrics = $dompdf->getFontMetrics();
        $this->regular = (string) $this->metrics->getFont(self::FONT, 'normal');
        $this->bold = (string) $this->metrics->getFont(self::FONT, 'bold');
        $this->width = $this->canvas->get_width() - 2 * self::LEFT;
        $this->height = $this->canvas->get_height();
        $this->y = self::TOP;

        return $dompdf;
    }

    /** The shop header: the logo (or the name) on the left, the requisites on the right, as on the order documents. */
    private function header(): void
    {
        $top = $this->y;
        $left = 0.0;
        $logo = $this->logo();

        if ($logo !== null) {
            [$path, $width, $height] = $logo;
            $scale = min(150 / $width, 46 / $height, 1);

            try {
                $this->canvas->image($path, self::LEFT, $top, $width * $scale, $height * $scale);
            } finally {
                @unlink($path);
            }

            $left = $height * $scale;
        } else {
            foreach ($this->wrap((string) $this->general->shop_name, $this->bold, 12.0, $this->width * 0.45) as $line) {
                $this->text(self::LEFT, $top + $left, $line, $this->bold, 12.0);
                $left += 15;
            }
        }

        $lines = array_filter([
            $logo !== null ? (string) $this->general->shop_name : '',
            (string) $this->legal->seller_details,
            (string) $this->general->address,
            implode(', ', array_filter((array) $this->general->phones)),
            (string) $this->general->email,
        ], fn (string $line): bool => $line !== '');
        $right = 0.0;

        foreach ($lines as $block) {
            foreach ($this->wrap($block, $this->regular, self::SIZE, $this->width * 0.52) as $line) {
                $this->text(self::LEFT + $this->width - $this->textWidth($line, $this->regular, self::SIZE), $top + $right, $line, $this->regular, self::SIZE, self::MUTED);
                $right += self::LINE;
            }
        }

        $this->y = $top + max($left, $right) + 6;
        $this->canvas->line(self::LEFT, $this->y, self::LEFT + $this->width, $this->y, self::INK, 1.2);
    }

    private function parties(StockReceipt $receipt): void
    {
        $rows = [
            __('receiving.pdf.recipient') => trim($this->general->shop_name."\n".$this->legal->seller_details),
            __('receiving.fields.supplier') => $receipt->supplier ?? '—',
        ];

        if ($receipt->supplier_doc_number || $receipt->supplier_doc_date) {
            $date = $receipt->supplier_doc_date === null ? '' : ' '.__('receiving.pdf.of_date', ['date' => $receipt->supplier_doc_date->format('d.m.Y')]);
            $rows[__('receiving.pdf.supplier_document')] = trim($receipt->supplier_doc_number.$date);
        }

        if ($receipt->status !== StockDocumentStatus::Posted) {
            $rows[__('receiving.fields.status')] = $receipt->status->label();
        }

        foreach ($rows as $label => $value) {
            $lines = $this->wrap($value, $this->regular, self::SIZE, $this->width - 115);
            $this->ensure(count($lines) * self::LINE);
            $this->text(self::LEFT, $this->y, (string) $label, $this->regular, self::SIZE, self::MUTED);

            foreach ($lines as $line) {
                $this->ensure(self::LINE);
                $this->text(self::LEFT + 115, $this->y, $line, $this->regular, self::SIZE);
                $this->y += self::LINE;
            }

            $this->y += 2;
        }
    }

    private function table(StockReceipt $receipt): void
    {
        $columns = self::COLUMNS;
        $columns['name'][0] = $this->width - array_sum(array_column(self::COLUMNS, 0));
        $headers = [
            'n' => '№', 'sku' => __('receiving.pdf.sku'), 'name' => __('receiving.pdf.name'),
            'qty' => __('receiving.pdf.qty'), 'price' => __('receiving.pdf.price'), 'sum' => __('receiving.pdf.sum'),
        ];
        $money = fn (?string $value): string => $value === null ? '—' : Money::format(Money::fromRubles($value));

        $head = $this->wrapCells($columns, $headers, $this->bold);
        $this->ensure(3 * self::LINE);
        $this->row($columns, $head, $this->bold, header: true);
        $number = 0;

        // Plain rows: the models of 500 lines are not needed.
        foreach ($receipt->items()->toBase()->get(['sku', 'name', 'variant_label', 'qty', 'price', 'total']) as $item) {
            $cells = [
                'n' => (string) ++$number,
                'sku' => (string) $item->sku,
                'name' => $item->name.($item->variant_label ? ' ('.$item->variant_label.')' : ''),
                'qty' => (string) $item->qty,
                'price' => $money($item->price === null ? null : (string) $item->price),
                'sum' => $money($item->price === null ? null : (string) $item->total),
            ];

            // Wrapped once: the lines give the height and are what is drawn.
            $lines = $this->wrapCells($columns, $cells, $this->regular);

            if (! $this->fits($this->rowHeight($lines))) {
                $this->newPage();
                $this->row($columns, $head, $this->bold, header: true);
            }

            $this->row($columns, $lines, $this->regular);
        }
    }

    /**
     * @param  array<string, array{float, bool}>  $columns
     * @param  array<string, string>  $cells
     * @return array<string, list<string>> the lines of every cell
     */
    private function wrapCells(array $columns, array $cells, string $font): array
    {
        $lines = [];

        foreach ($columns as $key => [$width]) {
            $lines[$key] = $this->wrap($cells[$key], $font, self::SIZE, $width - 2 * self::PAD);
        }

        return $lines;
    }

    /**
     * @param  array<string, list<string>>  $lines
     */
    private function rowHeight(array $lines): float
    {
        return max(1, ...array_map(count(...), array_values($lines))) * self::LINE + 2 * self::PAD;
    }

    /**
     * @param  array<string, array{float, bool}>  $columns
     * @param  array<string, list<string>>  $cells
     */
    private function row(array $columns, array $cells, string $font, bool $header = false): void
    {
        $height = $this->rowHeight($cells);
        $top = $this->y;
        $x = self::LEFT;

        if ($header) {
            $this->canvas->filled_rectangle($x, $top, $this->width, $height, self::HEAD_FILL);
            $this->canvas->line($x, $top, $x + $this->width, $top, self::RULE, 0.6);
        }

        foreach ($columns as $key => [$width, $right]) {
            $this->canvas->line($x, $top, $x, $top + $height, self::RULE, 0.6);
            $line = $top + self::PAD;

            foreach ($cells[$key] as $text) {
                $offset = $right ? $width - self::PAD - $this->textWidth($text, $font, self::SIZE) : self::PAD;
                $this->text($x + $offset, $line, $text, $font, self::SIZE);
                $line += self::LINE;
            }

            $x += $width;
        }

        $this->canvas->line($x, $top, $x, $top + $height, self::RULE, 0.6);
        $this->canvas->line(self::LEFT, $top + $height, $x, $top + $height, self::RULE, 0.6);
        $this->y = $top + $height;
    }

    private function totals(StockReceipt $receipt): void
    {
        $this->space(6);
        $this->ensure(4 * 14);
        $left = self::LEFT + $this->width * 0.55;
        $right = self::LEFT + $this->width;
        $rows = [
            [__('receiving.fields.items_count'), (string) $receipt->items_count, $this->regular, self::SIZE],
            [__('receiving.fields.units_count'), (string) $receipt->units_count, $this->regular, self::SIZE],
            [__('receiving.pdf.total'), Money::format(Money::fromRubles($receipt->total)), $this->bold, 10.5],
        ];

        foreach ($rows as $index => [$label, $value, $font, $size]) {
            if ($index === 2) {
                $this->canvas->line($left, $this->y, $right, $this->y, self::INK, 0.8);
                $this->y += 3;
            }

            $this->text($left, $this->y, $label, $font, $size);
            $this->text($right - $this->textWidth($value, $font, $size), $this->y, $value, $font, $size);
            $this->y += 14;
        }

        $this->space(6);
        $this->paragraph(__('receiving.pdf.total_in_words', ['words' => (new NumberToWordsRu)->rubles(Money::fromRubles($receipt->total))]), $this->bold, self::SIZE, self::LINE);
    }

    private function signatures(): void
    {
        $this->space(20);
        $this->ensure(48);
        $half = $this->width / 2;

        foreach (['handed_over', 'accepted'] as $index => $key) {
            $x = self::LEFT + $index * $half;
            $this->text($x, $this->y, __('receiving.pdf.'.$key), $this->regular, self::SIZE);
            $this->canvas->line($x, $this->y + 30, $x + $half - 20, $this->y + 30, self::INK, 0.6);
            $this->text($x, $this->y + 33, __('receiving.pdf.signature'), $this->regular, 7.5, self::MUTED);
        }

        $this->y += 44;
    }

    private function pageNumbers(): void
    {
        $label = __('pdf.history.page', ['page' => '{PAGE_NUM}', 'pages' => '{PAGE_COUNT}']);
        $width = $this->textWidth(__('pdf.history.page', ['page' => '00', 'pages' => '00']), $this->regular, 7.0);
        $this->canvas->page_text(self::LEFT + $this->width - $width, $this->height - 32, $label, $this->regular, 7.0, self::MUTED);
    }

    // ------------------------------------------------------------------

    private function space(float $points): void
    {
        $this->y += $points;
    }

    private function fits(float $height): bool
    {
        return $this->y + $height <= $this->height - self::BOTTOM;
    }

    private function ensure(float $height): void
    {
        if (! $this->fits($height) && $this->y > self::TOP) {
            $this->newPage();
        }
    }

    private function newPage(): void
    {
        $this->canvas->new_page();
        $this->y = self::TOP;
    }

    private function paragraph(string $text, string $font, float $size, float $leading): void
    {
        foreach ($this->wrap($text, $font, $size, $this->width) as $line) {
            $this->ensure($leading);
            $this->text(self::LEFT, $this->y, $line, $font, $size);
            $this->y += $leading;
        }
    }

    /**
     * @param  array<int, float>  $color
     */
    private function text(float $x, float $y, string $text, string $font, float $size, array $color = self::INK): void
    {
        $this->canvas->text($x, $y, $text, $font, $size, $color);
    }

    /**
     * The sum of the widths of the characters, each asked once: the canvas does no kerning, and measuring whole strings
     * again and again made long words cost minutes.
     */
    private function textWidth(string $text, string $font, float $size): float
    {
        $width = 0.0;

        foreach (mb_str_split($text) as $char) {
            $width += $this->charWidth($char, $font, $size);
        }

        return $width;
    }

    private function charWidth(string $char, string $font, float $size): float
    {
        return $this->charWidths[$font.'|'.$size][$char] ??= $this->metrics->getTextWidth($char, $font, $size);
    }

    /**
     * The text cut into lines no wider than `$width`: by words, a word longer than a line by characters. One pass, the
     * widths are added up.
     *
     * @return list<string>
     */
    private function wrap(string $text, string $font, float $size, float $width): array
    {
        $lines = [];
        $space = $this->charWidth(' ', $font, $size);

        foreach (preg_split('/\R/u', trim($text)) ?: [] as $paragraph) {
            $line = '';
            $used = 0.0;

            foreach (preg_split('/[ \t]+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $length = $this->textWidth($word, $font, $size);

                if ($line !== '' && $used + $space + $length <= $width) {
                    $line .= ' '.$word;
                    $used += $space + $length;

                    continue;
                }

                if ($line !== '') {
                    $lines[] = $line;
                }

                if ($length <= $width) {
                    $line = $word;
                    $used = $length;

                    continue;
                }

                $line = '';
                $used = 0.0;

                foreach (mb_str_split($word) as $char) {
                    $wide = $this->charWidth($char, $font, $size);

                    if ($line !== '' && $used + $wide > $width) {
                        $lines[] = $line;
                        $line = '';
                        $used = 0.0;
                    }

                    $line .= $char;
                    $used += $wide;
                }
            }

            $lines[] = $line;
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * The logo scaled down and written to a temporary PNG (the canvas takes a file).
     *
     * @return array{string, int, int}|null path, width, height
     */
    private function logo(): ?array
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
            $target = tempnam((string) config('dompdf.options.temp_dir'), 'logo');

            if ($target === false) {
                return null;
            }

            file_put_contents($target, (string) $image->toPng());

            return [$target, $image->width(), $image->height()];
        } catch (Throwable) {
            return null;
        }
    }
}
