<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Reports\ReportDirtyDays;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * RP-05 (D-237), only on the administrator's request: empty cost snapshots of old positions get today's purchase price
 * of the variant, else of the card. Positions without any purchase price stay empty. Batches of 500; the last one
 * starts the full rebuild of the reports.
 */
class BackfillOrderItemCosts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 500;

    public const BUDGET_SECONDS = 25.0;

    public int $tries = 1;

    public int $timeout = 40;

    public int $uniqueFor = 600;

    public function __construct(public int $afterId = 0, public float $budget = self::BUDGET_SECONDS) {}

    public function handle(ReportDirtyDays $days): void
    {
        $started = microtime(true);
        $after = $this->afterId;

        do {
            $items = DB::table('order_items')
                ->where('id', '>', $after)
                ->whereNull('cost_price')
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get(['id', 'product_id', 'variant_id']);

            if ($items->isEmpty()) {
                if ($days->enabled()) {
                    $days->rebuild();
                }

                return;
            }

            $variants = DB::table('product_variants')->whereIn('id', $items->pluck('variant_id')->filter()->unique()->all())->pluck('cost_price', 'id');
            $products = DB::table('products')->whereIn('id', $items->pluck('product_id')->filter()->unique()->all())->pluck('cost_price', 'id');
            $byCost = [];

            foreach ($items as $item) {
                $cost = ($item->variant_id !== null ? $variants->get($item->variant_id) : null)
                    ?? ($item->product_id !== null ? $products->get($item->product_id) : null);

                if ($cost !== null) {
                    $byCost[(string) $cost][] = $item->id;
                }
            }

            foreach ($byCost as $cost => $ids) {
                DB::table('order_items')->whereIn('id', $ids)->whereNull('cost_price')->update(['cost_price' => (string) $cost]);
            }

            $after = (int) $items->last()->id;
        } while (microtime(true) - $started < $this->budget);

        self::dispatch($after, $this->budget);
    }
}
