<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\ProductKind;
use App\Models\Product;
use Illuminate\Contracts\Cache\Repository;

/**
 * BN-14, NF-140: compares the caches of all bundles with the current figures of their components, in batches within a
 * time budget, resuming where the previous run stopped.
 */
final class BundleReconciler
{
    public const CURSOR_KEY = 'bundles.reconcile.cursor';

    public const BATCH = 200;

    public const BUDGET_SECONDS = 20;

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleAggregator $aggregator,
        private readonly Repository $cache,
    ) {}

    /**
     * @return array{enabled: bool, checked: int, changed: int}
     */
    public function run(?float $deadline = null): array
    {
        // A lost mark would leave existing bundles unsellable and unprotected: restore it while a bundle card exists.
        if (! $this->features->used() && Product::withTrashed()->where('kind', ProductKind::Bundle->value)->exists()) {
            $this->features->markUsed();
        }

        if (! $this->features->active()) {
            return ['enabled' => false, 'checked' => 0, 'changed' => 0];
        }

        $deadline ??= microtime(true) + self::BUDGET_SECONDS;
        $cursor = (int) $this->cache->get(self::CURSOR_KEY, 0);
        $checked = 0;
        $changed = 0;

        do {
            $ids = Product::query()->where('kind', ProductKind::Bundle->value)->where('id', '>', $cursor)
                ->orderBy('id')->limit(self::BATCH)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            if ($ids !== []) {
                $changed += $this->aggregator->refresh($ids);
                $checked += count($ids);
                $cursor = max($ids);
            }

            // The end of the list: the next run starts over.
            if (count($ids) < self::BATCH) {
                $cursor = 0;

                break;
            }
        } while (microtime(true) < $deadline);

        $this->cache->forever(self::CURSOR_KEY, $cursor);

        return ['enabled' => true, 'checked' => $checked, 'changed' => $changed];
    }
}
