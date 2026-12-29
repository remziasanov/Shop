<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Services\Export\XlsxBook;

/**
 * QO-03, QO-05: the sample file and «Скачать не найденное».
 */
final class QuickOrderWorkbook
{
    /**
     * A temporary .xlsx of «Артикул, Количество»; the caller deletes it.
     *
     * @param  iterable<array{sku: string, qty: int|null}>  $rows
     */
    public function write(iterable $rows): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qorder');
        $book = new XlsxBook($path);
        $book->sheet(__('b2b.quick.sheet'), [1 => 30, 2 => 15]);
        $book->header([__('b2b.quick.columns.sku'), __('b2b.quick.columns.qty')]);

        foreach ($rows as $row) {
            $book->row([$this->safe($row['sku']), $row['qty']]);
        }

        $book->close();

        return $path;
    }

    /** NF-177: the articles were typed by the customer; a text that looks like a formula is written with an apostrophe. */
    private function safe(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true) ? "'".$value : $value;
    }
}
