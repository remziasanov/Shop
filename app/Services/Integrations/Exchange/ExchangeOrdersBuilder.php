<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeOrdersBundles;
use App\Enums\ExchangeOrdersDocumentTotal;
use App\Enums\ExchangeOrdersFormat;
use App\Models\Order;
use App\Services\Export\OrdersExporter;
use App\Settings\IntegrationSettings;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Collection;

/**
 * IX-08, IX-09: writes one order export file, reading the requests in chunks. The file is complete wherever it stops
 * (a limit of requests or of time): what is left goes to the next file.
 */
final class ExchangeOrdersBuilder
{
    public const CHUNK = 200;

    public function __construct(
        private readonly ExchangeOrdersSelection $selection,
        private readonly OrdersExporter $spreadsheet,
        private readonly CommerceMlOrdersWriter $commerceMl,
    ) {}

    /**
     * @param  array{0: string, 1: int}|null  $after
     * @param  float|null  $deadline  microtime after which no further chunk is read
     */
    public function build(
        ExchangeOrdersFormat $format,
        string $path,
        ?array $after,
        CarbonInterface $until,
        bool $contacts,
        int $limit,
        ?float $deadline = null,
    ): ExchangeOrdersFile {
        $settings = app(IntegrationSettings::class);
        $parts = $settings->exchange_orders_bundles === ExchangeOrdersBundles::Parts;
        $fullTotal = $settings->exchange_orders_document_total === ExchangeOrdersDocumentTotal::Full;
        $relations = $format === ExchangeOrdersFormat::Xlsx ? $this->spreadsheet->exchangeRelations() : ['items.components'];
        $ids = [];
        $last = $after;

        /** @return Generator<int, Collection<int, Order>> $feed */
        $feed = function () use (&$ids, &$last, $until, $limit, $deadline, $relations): Generator {
            while (($take = min(self::CHUNK, $limit - count($ids))) > 0) {
                $orders = $this->selection->query($last, $until)->with($relations)->limit($take)->get();

                if ($orders->isEmpty()) {
                    return;
                }

                // Read the position before the writer sees the models: it may change their attributes.
                foreach ($orders as $order) {
                    $ids[] = $order->id;
                    $last = [(string) $order->updated_at?->format('Y-m-d H:i:s'), $order->id];
                }

                yield $orders;

                if ($orders->count() < $take || ($deadline !== null && microtime(true) >= $deadline)) {
                    return;
                }
            }
        };

        $rows = $format === ExchangeOrdersFormat::Xlsx
            ? $this->spreadsheet->writeExchange($feed(), $path, $contacts, $parts)
            : $this->commerceMl->write($feed(), $path, $contacts, $parts, $fullTotal);

        return new ExchangeOrdersFile(
            $ids,
            $rows,
            $ids === [] ? null : $last,
            $ids !== [] && $this->selection->query($last, $until)->exists(),
        );
    }
}
