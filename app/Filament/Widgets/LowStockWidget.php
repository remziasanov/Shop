<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Products\ProductResource;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\LowStockQuery;
use App\Settings\WarehouseSettings;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Cache;

/**
 * LS-08: «Мало на складе» on the dashboard: how many units are low and out, and the five with the least left. Two
 * queries, kept for 10 minutes; none while the thresholds are off.
 */
class LowStockWidget extends Widget
{
    public const CACHE_KEY = 'warehouse.low_stock.widget';

    public const CACHE_SECONDS = 600;

    public const ITEMS = 5;

    protected static ?int $sort = 3;

    protected string $view = 'filament.widgets.low-stock';

    public static function canView(): bool
    {
        return app(WarehouseSettings::class)->low_stock_enabled && app(PermissionService::class)->allowsCurrent('products.view');
    }

    /**
     * @return array{low: int, out: int, items: list<array{product_id: int, sku: string, name: string, available: int, threshold: int}>}
     */
    public function summary(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function (): array {
            $query = app(LowStockQuery::class);
            $items = $query->units()
                ->whereColumn('available', '<=', 'threshold')
                ->orderBy('available')->orderBy('sku')
                ->limit(self::ITEMS)->get()
                ->map(fn (object $row): array => [
                    'product_id' => (int) $row->product_id,
                    'sku' => (string) $row->sku,
                    'name' => (string) $row->name,
                    'available' => (int) $row->available,
                    'threshold' => (int) $row->threshold,
                ])->values()->all();

            return $query->counts() + ['items' => $items];
        });
    }

    public function listUrl(string $stock): string
    {
        return ProductResource::getUrl('index', ['filters' => ['stock' => ['value' => $stock]]]);
    }

    public function productUrl(int $id): string
    {
        return ProductResource::getUrl('edit', ['record' => $id]);
    }
}
