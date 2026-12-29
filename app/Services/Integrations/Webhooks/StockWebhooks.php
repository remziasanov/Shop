<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookEvent;
use App\Jobs\CollectStockWebhooks;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WebhookStockMark;
use Carbon\CarbonInterface;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * WH-10: marks the units whose stock or reserve changed. The figures are read a minute later, so ten changes of one unit
 * make one entry. Called by the stock journal, which sees every change of the two columns.
 */
final class StockWebhooks
{
    use DetectsConcurrencyErrors;

    /** Seconds between a change and the collection. */
    public const DELAY_SECONDS = 60;

    public const BATCH = 200;

    /** WH-10: the job takes at most this long, the rest goes to the next one. */
    public const BUDGET_SECONDS = 15.0;

    public function __construct(
        private readonly WebhookFeatures $features,
        private readonly WebhookEndpointIndex $index,
        private readonly WebhookOutbox $outbox,
    ) {}

    /**
     * Nothing is done while webhooks are off or no address takes stock changes.
     *
     * @param  iterable<Product|ProductVariant>  $units
     */
    public function touch(iterable $units): void
    {
        if (! $this->features->enabled() || $this->index->subscribers(WebhookEvent::StockChanged) === []) {
            return;
        }

        $keys = [];

        foreach ($units as $unit) {
            if ($unit instanceof ProductVariant) {
                $keys[$unit->product_id.':'.$unit->id] = [$unit->product_id, $unit->id];
            } elseif (! $unit->has_variants && ! $unit->isBundle()) {
                // A card with variants and a bundle are not units of stock.
                $keys[$unit->id.':0'] = [$unit->id, 0];
            }
        }

        if ($keys === []) {
            return;
        }

        DB::afterCommit(function () use ($keys): void {
            // The stock operation is committed: a failure here must not look like a failed order.
            try {
                $this->mark(array_values($keys));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @param  list<array{int, int}>  $keys  product id, variant id or 0
     */
    private function mark(array $keys): void
    {
        $now = now();
        // One lock order for all writers: two operations on the same units cannot deadlock each other.
        sort($keys);

        foreach (array_chunk($keys, 500) as $chunk) {
            $rows = array_map(fn (array $key): array => ['product_id' => $key[0], 'variant_key' => $key[1], 'marked_at' => $now], $chunk);

            try {
                $this->upsert($rows);
            } catch (Throwable $e) {
                if (! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }

                // A deadlock or a lock wait with another writer (the collector): the statement is rolled back, once more.
                $this->upsert($rows);
            }
        }

        CollectStockWebhooks::dispatch()->delay(self::DELAY_SECONDS);
    }

    /**
     * @param  list<array{product_id: int, variant_key: int, marked_at: CarbonInterface}>  $rows
     */
    private function upsert(array $rows): void
    {
        WebhookStockMark::query()->upsert($rows, ['product_id', 'variant_key'], ['marked_at']);
    }

    /**
     * One batch of marks becomes one message per address with the current figures.
     *
     * @return bool whether marks are left
     */
    public function collectBatch(): bool
    {
        if (! $this->features->enabled()) {
            return false;
        }

        $endpoints = $this->index->subscribers(WebhookEvent::StockChanged);

        return DB::transaction(function () use ($endpoints): bool {
            $marks = WebhookStockMark::query()->orderBy('id')->limit(self::BATCH)->lockForUpdate()->get();

            if ($marks->isEmpty()) {
                return false;
            }

            // Taken before the figures are read: a later change marks the unit again.
            WebhookStockMark::query()->whereKey($marks->modelKeys())->delete();

            $items = $endpoints === [] ? [] : $this->items($marks->all());

            foreach ($items === [] ? [] : $endpoints as $endpoint) {
                if (! $this->outbox->overflowed($endpoint['id'])) {
                    $this->outbox->add($endpoint['id'], WebhookEvent::StockChanged, ['items' => $items]);
                }
            }

            return $marks->count() === self::BATCH;
        });
    }

    /**
     * @param  array<int, WebhookStockMark>  $marks
     * @return list<array<string, mixed>>
     */
    private function items(array $marks): array
    {
        $productIds = [];
        $variantIds = [];

        foreach ($marks as $mark) {
            if ($mark->variant_key === 0) {
                $productIds[] = $mark->product_id;
            } else {
                $variantIds[] = $mark->variant_key;
            }
        }

        $items = [];

        if ($productIds !== []) {
            foreach (Product::query()->whereKey($productIds)->orderBy('id')->get(['id', 'sku', 'stock_qty', 'reserved_qty']) as $product) {
                $items[] = self::item((string) $product->sku, $product->stock_qty, (int) $product->reserved_qty);
            }
        }

        if ($variantIds !== []) {
            foreach (ProductVariant::query()->whereKey($variantIds)->orderBy('id')->get(['id', 'sku', 'stock_qty', 'reserved_qty']) as $variant) {
                $items[] = self::item((string) $variant->sku, $variant->stock_qty, (int) $variant->reserved_qty);
            }
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(string $sku, ?int $stock, int $reserved): array
    {
        return [
            'sku' => $sku,
            'stock' => $stock,
            'reserved' => $reserved,
            'available' => $stock === null ? null : max($stock - $reserved, 0),
            'tracked' => $stock !== null,
        ];
    }
}
