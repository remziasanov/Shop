<?php

declare(strict_types=1);

namespace App\Services\Cart;

/**
 * QO-02: «артикул количество», one position per line; the separator is a space, a tab, «;» or «,».
 *
 * A row is `['sku' => string, 'qty' => int|null, 'bad' => bool, 'all' => bool, 'error' => string|null]`:
 * `qty` null = not given, `bad` = a quantity of a file that is not a number, `all` = «Взять сколько есть».
 *
 * @phpstan-type Row array{sku: string, qty: int|null, bad: bool, all: bool, error: string|null}
 */
final class QuickOrderParser
{
    /** The longest article kept of a typed line (the column of a product holds 100 characters). */
    public const MAX_SKU = 100;

    /** Characters of a typed line that are looked at: no real line is longer, and the patterns stay cheap. */
    private const MAX_LINE = 300;

    /** A larger quantity is kept as this, so that sums cannot overflow; it is clamped to the cart limit anyway. */
    private const MAX_QTY = 1_000_000;

    /**
     * @return Row|null null for an empty line
     */
    public function line(string $line): ?array
    {
        $line = $this->trim(mb_substr($this->utf8($line), 0, self::MAX_LINE));

        if ($line === '') {
            return null;
        }

        if (preg_match('/^(.*?)[\s;,]+(\d+)$/u', $line, $match) === 1 && $this->trim($match[1]) !== '') {
            return $this->row($this->trim($match[1]), (int) min((float) $match[2], self::MAX_QTY));
        }

        return $this->row($line, null);
    }

    /**
     * The non-empty lines of the text field; repeated articles are added up (QO-04).
     *
     * @return list<Row>
     */
    public function text(string $text): array
    {
        $rows = [];

        foreach (preg_split('/\R/u', $this->utf8($text)) ?: [] as $line) {
            $row = $this->line($line);

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $this->merge($rows);
    }

    /** The number of non-empty lines, before repeated articles are added up. */
    public function lineCount(string $text): int
    {
        return count(array_filter(preg_split('/\R/u', $this->utf8($text)) ?: [], fn (string $line): bool => $this->line($line) !== null));
    }

    /**
     * @return Row
     */
    public function row(string $sku, ?int $qty, bool $bad = false): array
    {
        return ['sku' => mb_substr($sku, 0, self::MAX_SKU), 'qty' => $qty, 'bad' => $bad, 'all' => false, 'error' => null];
    }

    /**
     * QO-04: repeats of one article (case and edge spaces aside) become one line with the summed quantity; a repeat
     * without a quantity counts as 1.
     *
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    public function merge(array $rows): array
    {
        $merged = [];

        foreach ($rows as $row) {
            $key = self::key($row['sku']);

            if (! isset($merged[$key])) {
                $merged[$key] = $row;

                continue;
            }

            $merged[$key]['qty'] = min(($merged[$key]['qty'] ?? 1) + ($row['qty'] ?? 1), self::MAX_QTY);
            $merged[$key]['bad'] = $merged[$key]['bad'] || $row['bad'];
        }

        return array_values($merged);
    }

    public static function key(string $sku): string
    {
        return mb_strtolower(trim($sku));
    }

    private function utf8(string $text): string
    {
        return mb_scrub($text, 'UTF-8');
    }

    private function trim(string $text): string
    {
        return (string) preg_replace('/^[\s;,\x{FEFF}]+|[\s;,]+$/u', '', $this->utf8($text));
    }
}
