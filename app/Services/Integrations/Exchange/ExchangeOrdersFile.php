<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

/**
 * What an order export file holds (IX-08).
 */
final readonly class ExchangeOrdersFile
{
    /**
     * @param  list<int>  $ids  the requests in the file
     * @param  int  $rows  rows of the table or documents of the XML
     * @param  array{0: string, 1: int}|null  $last  position of the last request in the file
     * @param  bool  $more  requests of the window are left after it
     */
    public function __construct(public array $ids, public int $rows, public ?array $last, public bool $more) {}
}
