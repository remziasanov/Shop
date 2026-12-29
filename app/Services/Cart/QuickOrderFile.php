<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\ExchangeFormat;
use App\Exceptions\ExchangeFileException;
use App\Exceptions\ImportFileException;
use App\Exceptions\QuickOrderFileException;
use App\Services\Import\HeaderNormalizer;
use App\Services\Import\ImportReader;
use App\Services\Integrations\Exchange\ExchangeFileInspector;
use Generator;

/**
 * QO-03: an .xlsx or .csv of articles and quantities. The type is told by the content; an archive is checked before
 * anything reads it. Only the cells of the first sheet are read, streamed; a formula gives its stored result.
 *
 * @phpstan-import-type Row from QuickOrderParser
 */
final class QuickOrderFile
{
    public const MAX_KILOBYTES = 2048;

    public const MAX_UNPACKED_BYTES = 20 * 1024 * 1024;

    private const SKU_HEADERS = ['артикул', 'sku'];

    private const QTY_HEADERS = ['количество', 'колво', 'qty', 'quantity'];

    public function __construct(
        private readonly ExchangeFileInspector $inspector,
        private readonly ImportReader $reader,
        private readonly QuickOrderParser $parser,
    ) {}

    /**
     * @throws QuickOrderFileException
     */
    public function assertSafe(string $path): void
    {
        $magic = (string) file_get_contents($path, false, null, 0, 4);
        $format = str_starts_with($magic, "PK\x03\x04") || str_starts_with($magic, "PK\x05\x06") ? ExchangeFormat::Xlsx : ExchangeFormat::Csv;

        try {
            $this->inspector->assert($path, $format, self::MAX_UNPACKED_BYTES);
        } catch (ExchangeFileException) {
            throw new QuickOrderFileException(__('b2b.quick.errors.file_rejected'));
        }
    }

    /**
     * The data rows in their order (repeats not yet added up). Call {@see assertSafe()} first.
     *
     * @return Generator<int, Row>
     *
     * @throws QuickOrderFileException
     */
    public function rows(string $path): Generator
    {
        $skuColumn = 0;
        $qtyColumn = 1;
        $first = true;
        $headed = false;

        try {
            foreach ($this->reader->open($path) as $cells) {
                if ($first) {
                    $first = false;
                    $headers = array_map(fn (?string $cell): string => HeaderNormalizer::normalize((string) $cell), $cells);
                    $sku = $this->column($headers, self::SKU_HEADERS);
                    $qty = $this->column($headers, self::QTY_HEADERS);

                    if ($sku !== null || $qty !== null) {
                        // The columns are found by their headers; a header row is never data.
                        $headed = $sku !== null;
                        $skuColumn = $sku ?? ($qty === 0 ? 1 : 0);
                        $qtyColumn = $qty ?? ($skuColumn === 1 ? 0 : 1);

                        continue;
                    }
                }

                // One column without headers: «артикул количество» in one cell, as in the text field.
                if (! $headed && count($cells) === 1) {
                    $row = $this->parser->line((string) $cells[0]);
                } else {
                    $row = $this->row(trim((string) ($cells[$skuColumn] ?? '')), trim((string) ($cells[$qtyColumn] ?? '')));
                }

                if ($row !== null) {
                    yield $row;
                }
            }
        } catch (ImportFileException) {
            throw new QuickOrderFileException(__('b2b.quick.errors.file_rejected'));
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $names
     */
    private function column(array $headers, array $names): ?int
    {
        foreach ($headers as $column => $header) {
            if (in_array($header, $names, true)) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @return Row|null
     */
    private function row(string $sku, string $qty): ?array
    {
        if ($sku === '') {
            return null;
        }

        $sku = mb_scrub($sku, 'UTF-8');

        if ($qty === '') {
            return $this->parser->row($sku, null);
        }

        $number = preg_replace('/[\s\x{00A0}]+/u', '', $qty) ?? '';

        return preg_match('/^(\d{1,9})([.,]0+)?$/', $number, $match) === 1
            ? $this->parser->row($sku, (int) $match[1])
            : $this->parser->row($sku, null, bad: true);
    }
}
