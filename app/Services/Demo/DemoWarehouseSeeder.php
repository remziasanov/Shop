<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\OrderStatus;
use App\Enums\ReturnReason;
use App\Enums\ReturnState;
use App\Enums\StockDocumentType;
use App\Enums\StocktakeScope;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Returns\ReturnService;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\ReceivingService;
use App\Services\Warehouse\StocktakeService;
use App\Settings\WarehouseSettings;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Demo documents of stage 29 (NF-114), all through the services: two posted receipts and a draft, «low stock»
 * thresholds of five products, an unposted stocktake of a category counted by half, a partial return to stock, a full
 * write off and a draft return of completed demo requests. Nothing is sent, the switches of the section are on only in
 * memory and never saved. Every document is recognised by its `demo` comment; `shop:demo --fresh` removes it with its
 * journal rows.
 */
final class DemoWarehouseSeeder
{
    private const COMMENT = 'demo';

    /** The addresses of the demo requests of {@see DemoOrderSeeder}. */
    private const EMAILS = 'demo-order-%@example.com';

    private const PRODUCTS = [0, 1, 2, 3, 4];

    public function __construct(private readonly ReportDirtyDays $reportDays) {}

    /**
     * @return list<string> warnings
     */
    public function run(): array
    {
        $warnings = [];
        $settings = app(WarehouseSettings::class);
        $keys = ['receiving_enabled', 'stocktaking_enabled', 'returns_enabled', 'returns_notify_customer', 'returns_release_promo'];
        $before = array_map(fn (string $key): bool => $settings->{$key}, array_combine($keys, $keys));
        $events = app('events');

        $this->thresholds();
        $actor = $this->actor();

        if ($actor === null) {
            return [(string) __('demo.warehouse_need_staff')];
        }

        try {
            $settings->receiving_enabled = true;
            $settings->stocktaking_enabled = true;
            $settings->returns_enabled = true;
            $settings->returns_notify_customer = false;
            $settings->returns_release_promo = false;
            // NF-114: no mail and no messages for made-up documents.
            Event::swap(new NullDispatcher($events));

            foreach ([
                'receipts' => fn () => $this->receipts($actor),
                'stocktake' => fn () => $this->stocktake($actor),
                'returns' => fn () => $this->returns($actor),
            ] as $name => $step) {
                try {
                    $step();
                } catch (Throwable $e) {
                    $warnings[] = 'demo '.$name.': '.$e->getMessage();
                }
            }
        } finally {
            Event::swap($events);

            foreach ($before as $key => $value) {
                $settings->{$key} = $value;
            }
        }

        return $warnings;
    }

    /** Removes the demo documents and their journal rows; runs before the demo requests are removed. */
    public function fresh(): void
    {
        $this->removeReturns($this->demoOrderIds());
        $receipts = StockReceipt::query()->where('comment', 'like', self::COMMENT.'%')->pluck('id');
        $stocktakes = Stocktake::query()->where('comment', 'like', self::COMMENT.'%')->pluck('id');

        $this->removeMovements(StockDocumentType::Receipt, $receipts->all());
        $this->removeMovements(StockDocumentType::Stocktake, $stocktakes->all());

        StockReceipt::query()->whereKey($receipts->all())->delete();
        Stocktake::query()->whereKey($stocktakes->all())->delete();
    }

    /**
     * The returns of the demo requests with their journal rows; the requests go after them. A return of any other order
     * stays, whatever its comment says.
     *
     * @param  array<int, int>  $orderIds
     */
    public function removeReturns(array $orderIds): void
    {
        $returns = OrderReturn::query()->whereIn('order_id', $orderIds)->pluck('id');
        $this->removeMovements(StockDocumentType::CustomerReturn, $returns->all());
        OrderReturn::query()->whereKey($returns->all())->delete();
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function removeMovements(StockDocumentType $type, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            StockMovement::query()->where('source_type', $type->value)->whereIn('source_id', $chunk)->delete();
        }
    }

    /**
     * @return array<int, int>
     */
    private function demoOrderIds(): array
    {
        return Order::withTrashed()->where('customer_email', 'like', self::EMAILS)->pluck('id')->all();
    }

    private function actor(): ?User
    {
        $permissions = app(PermissionService::class);

        return User::query()->where('is_active', true)->orderBy('id')->get()
            ->first(fn (User $user): bool => $permissions->allowsAll($user, ['stock_receipts.create', 'stock_receipts.post', 'stocktakes.create', 'returns.create', 'returns.post']));
    }

    /** Five demo products get a threshold, half of them low right away. */
    private function thresholds(): void
    {
        foreach (self::PRODUCTS as $position => $index) {
            $product = $this->product($index);

            if ($product !== null && $product->low_stock_threshold === null) {
                $product->low_stock_threshold = $position % 2 === 0 ? max(1, (int) $product->stock_qty + 2) : 2;
                $product->save();
            }
        }
    }

    private function receipts(User $actor): void
    {
        if (StockReceipt::query()->where('comment', 'like', self::COMMENT.'%')->exists()) {
            return;
        }

        $service = app(ReceivingService::class);

        foreach ([[1, [0, 1, 2], true], [2, [3, 4], true], [3, [5, 10], false]] as [$number, $indexes, $post]) {
            $lines = [];

            foreach ($indexes as $index) {
                $product = $this->product($index);

                if ($product !== null) {
                    $lines[] = ['product_id' => $product->id, 'variant_id' => null, 'qty' => 5 + $number, 'price' => $product->cost_price];
                }
            }

            $receipt = $service->create(['supplier' => 'Демо-поставщик '.$number, 'comment' => self::COMMENT.': поставка '.$number, 'update_costs' => false], $lines, $actor);

            if ($post && $lines !== []) {
                $service->post($receipt->id, $receipt->version, $actor);
            }
        }
    }

    private function stocktake(User $actor): void
    {
        $service = app(StocktakeService::class);

        if (Stocktake::query()->where('comment', 'like', self::COMMENT.'%')->exists() || $service->hasOpen()) {
            return;
        }

        $category = Category::query()->where('slug', 'like', DemoCatalogSeeder::SLUG_PREFIX.'%')
            ->whereHas('products', fn ($query) => $query->whereNotNull('stock_qty'))->orderBy('sort_order')->first();

        if ($category === null) {
            return;
        }

        $stocktake = $service->create([
            'scope' => StocktakeScope::Categories->value, 'category_ids' => [$category->id], 'comment' => self::COMMENT.': пересчёт категории',
        ], $actor);

        $items = $stocktake->items()->whereNotNull('book_qty')->orderBy('id')->get();

        foreach ($items->take(intdiv($items->count() + 1, 2)) as $item) {
            $service->setCounted($stocktake, $item->id, (int) $item->book_qty, $actor);
        }
    }

    private function returns(User $actor): void
    {
        if (OrderReturn::query()->whereIn('order_id', $this->demoOrderIds())->exists()) {
            return;
        }

        $service = app(ReturnService::class);
        // Completed demo requests with something to return, oldest first: partial to stock, full write off, a draft.
        $orders = Order::query()->with('items')->where('customer_email', 'like', self::EMAILS)
            ->where('status', OrderStatus::Completed->value)->where('return_state', ReturnState::None->value)->orderBy('id')->get()
            ->filter(fn (Order $order): bool => $service->blockReason($order) === null)->values();

        $partial = $orders->first(fn (Order $order): bool => $order->items->sum('qty') > 1);
        $others = $orders->reject(fn (Order $order): bool => $order->id === $partial?->id)->values();
        $touched = [];

        foreach ([
            [$partial, ReturnReason::NotSuitable, false, true],
            [$others->first(), ReturnReason::Defect, true, true],
            [$others->get(1), ReturnReason::NotSuitable, false, false],
        ] as [$order, $reason, $everything, $post]) {
            if (! $order instanceof Order) {
                continue;
            }

            $lines = $everything
                ? $order->items->map(fn ($item): array => ['order_item_id' => $item->id, 'qty' => $item->qty])->all()
                : [['order_item_id' => $order->items->first()->id, 'qty' => 1]];
            $return = $service->create($order->id, ['reason' => $reason->value, 'reason_comment' => self::COMMENT, 'lines' => array_values($lines)], $actor);

            if ($post) {
                // The reports of a shop that never used returns stay without them.
                $service->post($return->id, (int) $order->refresh()->version, $return->version, $actor, markUsed: false);
                $touched[] = $order;
            }
        }

        // RT-16: the report listener is muted with the events.
        if ($this->reportDays->enabled()) {
            foreach ($touched as $order) {
                $this->reportDays->markOrder($order);
            }
        }
    }

    private function product(int $index): ?Product
    {
        return Product::query()->where('sku', DemoCatalogSeeder::sku($index))->where('has_variants', false)->whereNotNull('stock_qty')->first();
    }
}
