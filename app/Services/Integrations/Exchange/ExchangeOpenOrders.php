<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\OrderStatus;
use App\Models\Import;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Settings\IntegrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * IX-11, the source setting `stock_minus_open`: what the shop has taken from stock for orders the accounting program
 * does not know yet: those that went into no order export, or (the export off) those made after the time of the file.
 */
final class ExchangeOpenOrders
{
    private const BATCH = 500;

    public function applies(Import $import): bool
    {
        return (bool) ($import->analysis['exchange']['minus_open'] ?? false);
    }

    /**
     * @param  list<string>  $skus
     * @return array<string, int> by lower-cased article; articles without open orders are absent
     */
    public function quantities(Import $import, array $skus): array
    {
        if ($skus === [] || ! $this->applies($import)) {
            return [];
        }

        $found = [];

        foreach (array_chunk(array_values(array_unique($skus)), self::BATCH) as $chunk) {
            $products = [];
            $variants = [];

            foreach (Product::query()->whereIn('sku', $chunk)->get(['id', 'sku']) as $product) {
                $products[$product->id] = mb_strtolower($product->sku, 'UTF-8');
            }

            foreach (ProductVariant::query()->whereIn('sku', $chunk)->get(['id', 'sku']) as $variant) {
                $variants[$variant->id] = mb_strtolower($variant->sku, 'UTF-8');
            }

            foreach (['order_items', 'order_item_components'] as $table) {
                foreach ([['variant_id', $variants], ['product_id', $products]] as [$column, $names]) {
                    if ($names === []) {
                        continue;
                    }

                    $rows = $this->lines($table, $import)
                        ->whereIn('line.'.$column, array_keys($names))
                        ->when($column === 'product_id', fn (Builder $query) => $query->whereNull('line.variant_id'))
                        ->groupBy('line.'.$column)
                        ->selectRaw('line.'.$column.' as unit, sum(line.stock_applied_qty) as total')
                        ->get();

                    foreach ($rows as $row) {
                        $sku = $names[(int) $row->unit];
                        $found[$sku] = ($found[$sku] ?? 0) + (int) $row->total;
                    }
                }
            }
        }

        return $found;
    }

    private function lines(string $table, Import $import): Builder
    {
        $settings = app(IntegrationSettings::class);
        $query = DB::table($table.' as line')->where('line.stock_applied_qty', '>', 0);

        if ($table === 'order_item_components') {
            $query->join('order_items as item', 'item.id', '=', 'line.order_item_id')->join('orders', 'orders.id', '=', 'item.order_id');
        } else {
            $query->join('orders', 'orders.id', '=', 'line.order_id');
        }

        $query->whereNull('orders.deleted_at')->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::Expired->value]);

        if ($settings->exchange_orders_enabled) {
            return $query->whereNull('orders.exchange_exported_at')->whereIn('orders.type', $settings->exchange_orders_types);
        }

        $since = CarbonImmutable::parse((string) ($import->analysis['exchange']['file_time'] ?? $import->created_at));

        return $query->where('orders.created_at', '>', $since->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'));
    }
}
