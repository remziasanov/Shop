<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleIssue;
use App\Enums\PriceChangeSource;
use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\Home\HomePageRenderer;
use App\Services\Pricing\PriceChangeContext;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * BN-13, BN-18, D-327: the cache of the bundle cards («can be assembled», the reason, the sum of the parts and the
 * calculated price). The only database writer of the stock columns of a bundle, and only for `kind = bundle`.
 *
 * {@see touch()} only remembers ids and waits for the commit: at that moment the process holds no other locks, so
 * writing a bundle row cannot deadlock with orders. A rolled back transaction discards the callback; the ids stay and
 * are recomputed by the next one (a recompute is idempotent).
 */
final class BundleAggregator
{
    /** NF-140: bundles one request refreshes; the rest waits for `shop:bundles`. */
    public const LIMIT = 200;

    /** @var array<int, true> */
    private array $pending = [];

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleLoader $loader,
        private readonly BundleAvailability $availability,
        private readonly BundlePricer $pricer,
        private readonly PriceChangeContext $context,
    ) {}

    /**
     * These products (components, or bundles themselves) changed. Nothing happens while no bundle exists.
     *
     * @param  iterable<int>  $productIds
     */
    public function touch(iterable $productIds): void
    {
        if (! $this->features->active()) {
            return;
        }

        foreach ($productIds as $id) {
            $this->pending[(int) $id] = true;
        }

        if ($this->pending !== []) {
            // The operation is committed already: a failure here must not look like a failed order. The exception
            // handler reports it without query values and addresses.
            DB::afterCommit(function (): void {
                try {
                    $this->flush();
                } catch (Throwable $e) {
                    report($e);
                }
            });
        }
    }

    public function flush(): void
    {
        if ($this->pending === []) {
            return;
        }

        $ids = array_keys($this->pending);
        $this->pending = [];

        $bundleIds = DB::table('bundle_items')
            ->whereIn('product_id', $ids)
            ->orWhereIn('bundle_id', $ids)
            ->distinct()
            ->orderBy('bundle_id')
            ->limit(self::LIMIT)
            ->pluck('bundle_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $this->refresh($bundleIds);
    }

    /**
     * BN-56, NF-159: the switch or the price base of the choice changed; what exceeds the batch waits for
     * `shop:bundles`.
     */
    public function refreshChoices(): void
    {
        if (! $this->features->active()) {
            return;
        }

        $this->refresh(Product::query()->where('kind', ProductKind::Bundle->value)->where('bundle_has_choice', true)
            ->orderBy('id')->limit(self::LIMIT)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * Recompute and write what differs.
     *
     * @param  list<int>  $bundleIds
     * @return int number of bundles that changed
     */
    public function refresh(array $bundleIds): int
    {
        if ($bundleIds === []) {
            return 0;
        }

        $rows = $this->loader->rows($bundleIds);
        $products = $this->loader->products(array_values(array_unique([...$bundleIds, ...$this->loader->productIds($rows)])));
        $parts = $this->loader->assemble($rows, $products, $this->loader->variants($this->loader->variantIds($rows), $this->loader->openProductIds($rows)));
        $changed = 0;
        $stockChanged = false;

        foreach ($bundleIds as $id) {
            $bundle = $products->get($id);

            if ($bundle === null || ! $bundle->isBundle()) {
                continue;
            }

            $own = $parts[$id] ?? [];
            // The cache mirrors the raw figures of the units, like the columns of any product.
            $quote = $this->availability->evaluate($bundle, $own, true);
            // BN-61: a choosable row counts at the price of its base variant.
            $base = BundleChoice::base($own, $this->features->choicePriceBase());
            $sum = $base === null ? null : $this->pricer->retailSum($base);
            // Without a variant to take the price of, the last sum stays.
            if ($base === null) {
                $sum = $bundle->bundle_parts_price === null ? null : Money::fromRubles($bundle->bundle_parts_price);
            }

            $wanted = [
                'stock_qty' => $quote->qty,
                'reserved_qty' => 0,
                'bundle_issue' => $quote->issue?->value,
                'bundle_parts_price' => $sum === null ? null : Money::toRubles($sum),
            ];

            $same = $bundle->stock_qty === $wanted['stock_qty'] && $bundle->reserved_qty === 0
                && $bundle->bundle_issue === $quote->issue
                && ($bundle->bundle_parts_price === null ? $sum === null : $sum !== null && Money::fromRubles($bundle->bundle_parts_price) === $sum);

            if (! $same) {
                DB::table('products')->where('id', $id)->where('kind', ProductKind::Bundle->value)->update($wanted);
                $stockChanged = true;
            }

            $repriced = $this->reprice($bundle, $quote->issue, $sum);

            if (! $same || $repriced) {
                $changed++;
            }
        }

        if ($stockChanged) {
            HomePageRenderer::forget();
        }

        return $changed;
    }

    /**
     * BN-18: a calculated price follows the parts; written like any price change (history, group prices).
     */
    private function reprice(Product $bundle, ?BundleIssue $issue, ?int $sum): bool
    {
        // A composition with a missing part keeps its last price.
        if (in_array($issue, [BundleIssue::Empty, BundleIssue::ComponentDeleted, BundleIssue::ComponentVariants, BundleIssue::ChoiceOff, BundleIssue::ChoiceEmpty], true)) {
            return false;
        }

        $price = $this->pricer->calculate($bundle->bundle_price_mode, $bundle->bundle_discount, $sum);

        if ($price === null || Money::fromRubles((string) $bundle->base_price) === $price) {
            return false;
        }

        // A fresh model: the loaded one may carry stale cache columns.
        $model = Product::withTrashed()->find($bundle->id);

        if ($model === null) {
            return false;
        }

        $model->base_price = Money::toRubles($price);
        // The user of an outer context (a bulk action, an import) stays the author.
        $this->context->run(PriceChangeSource::Bundle, null, fn (): bool => $model->save(), $this->context->userId());

        return true;
    }
}
