<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\StorefrontSection;
use App\Models\Import;
use App\Models\Product;
use App\Services\Access\CatalogAccess;
use App\Services\Seo\IndexNowQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * FD-19: after an import the products it touched (`updated_at` not before its start) that the guest sees are queued for
 * IndexNow, in chunks of 1000 for at most {@see self::STEP_SECONDS} seconds per job.
 */
class QueueIndexNowAfterImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CHUNK = 1000;

    public const STEP_SECONDS = 25;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public int $importId, public int $cursor = 0) {}

    public function handle(IndexNowQueue $queue, CatalogAccess $catalog): void
    {
        $import = Import::query()->find($this->importId);
        $access = $catalog->guest();

        if ($import === null || ! $queue->enabled() || ! $access->allowsSection(StorefrontSection::Catalog)) {
            return;
        }

        $since = $import->started_at ?? $import->created_at;
        $deadline = microtime(true) + self::STEP_SECONDS;
        $cursor = $this->cursor;

        do {
            $query = Product::query()->active()
                ->where('products.id', '>', $cursor)
                ->where('products.updated_at', '>=', $since)
                ->orderBy('products.id')
                ->limit(self::CHUNK);
            $access->applyToProducts($query);
            $products = $query->get(['id', 'slug']);

            if ($products->isEmpty()) {
                return;
            }

            $queue->add($products->map(fn (Product $product): string => route('product.show', $product->slug, false))->values()->all());
            $cursor = (int) $products->last()->getKey();

            if ($products->count() < self::CHUNK) {
                return;
            }
        } while (microtime(true) < $deadline);

        self::dispatch($this->importId, $cursor);
    }
}
