<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PriceSource;
use App\Enums\ReportDimension;
use App\Enums\ReportSaleMode;
use App\Enums\ReturnDisposition;
use App\Enums\StockDocumentStatus;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * RP-06, RP-07: recalculates one whole day of the sales aggregates from the orders (D-236). Orders are read in
 * chunks of 500, figures are summed in integer kopecks, then the rows of the day are replaced in one transaction.
 *
 * RT-14: once returns have been posted, the returns posted on the day are read too (in chunks of 500, five queries a
 * chunk) and added to the same rows of the cuts their orders belong to.
 *
 * Keys of `report_daily_sales.dim_key` (RP-06; every UTM part cut to 100 characters, joined by \x1F): source
 * «source\x1Fmedium», «\x1E{manual source}» or '' (not known); campaign «source\x1Fmedium\x1Fcampaign» or '' (no
 * campaign); control characters are removed from every part. Group: the id, DELETED (a name without an id) or ''.
 */
final class SalesReportBuilder
{
    public const CHUNK = 500;

    private const SEPARATOR = "\x1F";

    /** Starts the source key of a manual order; no UTM value begins with a control character. */
    public const MANUAL = "\x1E";

    /** The key of a customer group that no longer exists. */
    public const DELETED = 'deleted';

    /** RP-07: the first pause after a failed attempt and the longest one, minutes; each attempt doubles it. */
    private const BACKOFF_MINUTES = 10;

    private const BACKOFF_MAX_MINUTES = 1440;

    /** A mark of a day that is being calculated: a later change writes a newer value and keeps the day dirty. */
    private const CLAIMED = '2000-01-01 00:00:00';

    private const KEY_LENGTH = 320;

    /** RP-06: the length of each part of a source or campaign key. */
    private const PART_LENGTH = 100;

    private const METRICS = ['orders_count', 'items_qty', 'goods_total', 'discount_total', 'delivery_total', 'revenue', 'costed_goods_total', 'cost_total',
        'returns_count', 'returns_qty', 'returns_restock_qty', 'returns_goods_total', 'returns_delivery_total', 'returns_costed_total', 'returns_cost_total',
        'certificate_total', 'points_total'];

    private const MONEY = ['goods_total', 'discount_total', 'delivery_total', 'revenue', 'costed_goods_total', 'cost_total',
        'returns_goods_total', 'returns_delivery_total', 'returns_costed_total', 'returns_cost_total', 'certificate_total', 'points_total'];

    private const PRODUCT_MONEY = ['goods_total', 'costed_goods_total', 'cost_total', 'returns_goods_total', 'returns_costed_total', 'returns_cost_total'];

    private const RETURN_COLUMNS = ['id', 'channel', 'utm_source', 'utm_medium', 'utm_campaign', 'manual_source', 'customer_id', 'customer_phone',
        'customer_group_id', 'customer_group_name', 'promo_code', 'manager_id', 'payment_status'];

    /** @var array<string, array<string, array<string, mixed>>> dimension => key => row */
    private array $sales = [];

    /** @var array<string, array<string, int>> «product:variant» => row */
    private array $products = [];

    /** @var array<int, int> product id => category id */
    private array $categories = [];

    public function __construct(private readonly ManualDiscountAllocator $allocator) {}

    /**
     * The status condition of RP-02 on `orders` (soft deleted requests are excluded by the caller).
     */
    public static function whereSale(Builder $query, ReportSaleMode $mode): void
    {
        $statuses = match ($mode) {
            ReportSaleMode::Placed => [OrderStatus::New, OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Shipped, OrderStatus::Completed],
            ReportSaleMode::Confirmed => [OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Shipped, OrderStatus::Completed],
            ReportSaleMode::Completed => [OrderStatus::Completed],
        };

        $query->whereNull('orders.deleted_at')->where(function (Builder $query) use ($statuses): void {
            $query->where(function (Builder $query) use ($statuses): void {
                $query->where('orders.type', OrderType::Order->value)
                    ->whereIn('orders.status', array_map(fn (OrderStatus $status): string => $status->value, $statuses));
            })->orWhere(function (Builder $query): void {
                $query->where('orders.type', OrderType::Reservation->value)->where('orders.status', OrderStatus::Completed->value);
            });
        });
    }

    /**
     * Recalculate the day and clear its mark, unless the day was changed meanwhile.
     */
    public function recalculate(string $day): void
    {
        DB::table('report_days')->insertOrIgnore(['day' => $day, 'dirty_at' => now()]);
        $state = DB::table('report_days')->where('day', $day)->first(['dirty_at', 'failed_attempts']);
        $read = $state?->dirty_at;

        // Counted before the work: a crash or a timeout backs off like an exception. replace() resets it.
        $attempt = (int) ($state->failed_attempts ?? 0) + 1;
        $pause = min(self::BACKOFF_MINUTES * 2 ** min($attempt - 1, 10), self::BACKOFF_MAX_MINUTES);
        DB::table('report_days')->where('day', $day)->update(['failed_attempts' => $attempt, 'retry_after' => now()->addMinutes($pause)]);

        if ($read !== null) {
            DB::table('report_days')->where('day', $day)->where('dirty_at', $read)->update(['dirty_at' => self::CLAIMED]);
        }

        // RP-02: read after the claim and from the store, not from the values a long running job loaded earlier. A mode
        // saved before this point is used; a rebuild that comes later overwrites the claim, so the day stays dirty.
        $settings = app(OrderDeskSettings::class);
        $settings->refresh();

        // RT-16: one read of the stored row, never of the settings cache: a posting that commits while this runs could
        // otherwise leave the old empty value in the cache for good.
        $used = app(WarehouseSettings::class)->getRepository()->getPropertyPayload(WarehouseSettings::group(), 'returns_used_at');

        $this->calculate($day, $settings->report_sale_mode, $used !== null);
        $this->replace($day);

        $this->sales = [];
        $this->products = [];
        $this->categories = [];

        $settings->refresh();

        if ($settings->reports_timezone === null) {
            $settings->reports_timezone = (string) config('app.timezone');
            $settings->save();
        }
    }

    private function calculate(string $day, ReportSaleMode $mode, bool $returns): void
    {
        $this->sales = [];
        $this->products = [];
        $this->categories = [];

        $start = CarbonImmutable::createFromFormat('!Y-m-d', $day, (string) config('app.timezone'));
        assert($start instanceof CarbonImmutable);

        $query = DB::table('orders')
            ->select([
                'id', 'channel', 'total', 'items_total', 'auto_discount', 'promo_discount', 'manual_discount', 'delivery_price', 'utm_source',
                'utm_medium', 'utm_campaign', 'manual_source', 'customer_id', 'customer_phone', 'customer_group_id',
                'customer_group_name', 'promo_code', 'manager_id', 'payment_status', 'certificate_amount', 'points_discount',
            ])
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $start->addDay()->format('Y-m-d H:i:s'));
        self::whereSale($query, $mode);

        $query->chunkById(self::CHUNK, function (Collection $orders) use ($mode): void {
            $this->chunk($orders, $mode);
        });

        if ($returns) {
            DB::table('order_returns')
                ->select(['id', 'order_id', 'reason', 'delivery_refund'])
                ->where('status', StockDocumentStatus::Posted->value)
                ->where('posted_at', '>=', $start->format('Y-m-d H:i:s'))
                ->where('posted_at', '<', $start->addDay()->format('Y-m-d H:i:s'))
                ->chunkById(self::CHUNK, function (Collection $chunk) use ($mode): void {
                    $this->returnsChunk($chunk, $mode);
                });
        }

        $this->labelManagers();
    }

    /**
     * @param  Collection<int, \stdClass>  $orders
     */
    private function chunk(Collection $orders, ReportSaleMode $mode): void
    {
        $items = DB::table('order_items')
            ->whereIn('order_id', $orders->pluck('id')->all())
            ->orderBy('id')
            ->get(['id', 'order_id', 'product_id', 'variant_id', 'qty', 'total', 'auto_discount', 'promo_discount', 'points_discount', 'cost_price', 'price_source', 'price_list_name']);

        $unknown = $items->pluck('product_id')->filter()->unique()
            ->reject(fn (mixed $id): bool => isset($this->categories[(int) $id]))->values()->all();

        if ($unknown !== []) {
            foreach (DB::table('products')->whereIn('id', $unknown)->pluck('category_id', 'id') as $id => $category) {
                $this->categories[(int) $id] = (int) $category;
            }
        }

        $byCustomer = $this->firstSales($orders, 'customer_id', $mode);
        $byPhone = $this->firstSales($orders, 'customer_phone', $mode);
        $itemsByOrder = $items->groupBy('order_id');

        foreach ($orders as $order) {
            $this->addOrder($order, $itemsByOrder->get($order->id, collect()), $this->isRepeat($order, $byCustomer, $byPhone));
        }
    }

    /**
     * RT-14, RT-15: the returns of one chunk. A return goes to the rows of its order (the dimensions of the order as
     * they are now) and, by position, to the product rows; its reason has a cut of its own.
     *
     * @param  Collection<int, \stdClass>  $returns
     */
    private function returnsChunk(Collection $returns, ReportSaleMode $mode): void
    {
        $lines = DB::table('order_return_items')
            ->join('order_items', 'order_items.id', '=', 'order_return_items.order_item_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereIn('order_return_items.return_id', $returns->pluck('id')->all())
            ->orderBy('order_return_items.id')
            ->get([
                'order_return_items.return_id', 'order_return_items.qty', 'order_return_items.disposition', 'order_return_items.amount',
                'order_return_items.cost_price', 'order_items.product_id', 'order_items.variant_id', 'products.category_id',
            ])
            ->groupBy('return_id');

        $orders = DB::table('orders')->whereIn('id', $returns->pluck('order_id')->unique()->values()->all())->get(self::RETURN_COLUMNS)->keyBy('id');
        $byCustomer = $this->firstSales($orders->values(), 'customer_id', $mode);
        $byPhone = $this->firstSales($orders->values(), 'customer_phone', $mode);

        foreach ($returns as $return) {
            $order = $orders->get($return->order_id);

            if ($order === null) {
                continue;
            }

            $this->addReturn($return, $order, $lines->get($return->id, collect()), $this->isRepeat($order, $byCustomer, $byPhone));
        }
    }

    /**
     * @param  Collection<int, \stdClass>  $lines
     */
    private function addReturn(\stdClass $return, \stdClass $order, Collection $lines, bool $repeat): void
    {
        $values = array_fill_keys(self::METRICS, 0);
        $values['returns_count'] = 1;
        $values['returns_delivery_total'] = Money::fromRubles($return->delivery_refund);

        foreach ($lines as $line) {
            $amount = Money::fromRubles($line->amount);
            $qty = (int) $line->qty;
            $restock = $line->disposition === ReturnDisposition::Restock->value;
            // RT-15: a written off unit keeps its cost as a loss: only goods back on stock give the cost back.
            $cost = $line->cost_price === null || ! $restock ? 0 : Money::fromRubles($line->cost_price) * $qty;
            $costed = $line->cost_price === null ? 0 : $amount;

            $values['returns_qty'] += $qty;
            $values['returns_restock_qty'] += $restock ? $qty : 0;
            $values['returns_goods_total'] += $amount;
            $values['returns_costed_total'] += $costed;
            $values['returns_cost_total'] += $cost;

            $product = (int) $line->product_id;
            $variant = (int) $line->variant_id;
            $key = $product.':'.$variant;
            $this->categories[$product] ??= (int) $line->category_id;
            $row = $this->products[$key] ?? $this->emptyProduct($product, $variant);
            $row['returns_qty'] += $qty;
            $row['returns_goods_total'] += $amount;
            $row['returns_costed_total'] += $costed;
            $row['returns_cost_total'] += $cost;
            $this->products[$key] = $row;
        }

        $this->addToCuts($order, $repeat, $values, $values);
        $this->add(ReportDimension::ReturnReason, (string) $return->reason, null, $values);
    }

    /**
     * @param  array<string, int>  $byCustomer
     * @param  array<string, int>  $byPhone
     */
    private function isRepeat(\stdClass $order, array $byCustomer, array $byPhone): bool
    {
        $id = (int) $order->id;

        return ($order->customer_id !== null && ($byCustomer[(string) $order->customer_id] ?? $id) < $id)
            || ((string) $order->customer_phone !== '' && ($byPhone[(string) $order->customer_phone] ?? $id) < $id);
    }

    /**
     * @return array<string, int>
     */
    private function emptyProduct(int $product, int $variant): array
    {
        return [
            'product_id' => $product, 'variant_id' => $variant, 'category_id' => $this->categories[$product] ?? 0,
            'orders_count' => 0, 'qty' => 0, 'goods_total' => 0, 'costed_qty' => 0, 'costed_goods_total' => 0, 'cost_total' => 0,
            'returns_qty' => 0, 'returns_goods_total' => 0, 'returns_costed_total' => 0, 'returns_cost_total' => 0,
        ];
    }

    /**
     * RP-13: the lowest sale id per customer or phone, one query per chunk. The phone is only used in the condition.
     *
     * @param  Collection<int, \stdClass>  $orders
     * @return array<string, int>
     */
    private function firstSales(Collection $orders, string $column, ReportSaleMode $mode): array
    {
        $values = $orders->pluck($column)->filter(fn (mixed $value): bool => $value !== null && (string) $value !== '')->unique()->values()->all();

        if ($values === []) {
            return [];
        }

        $query = DB::table('orders')->whereIn($column, $values)->groupBy($column)->selectRaw($column.' as grouped, min(id) as first_id');
        self::whereSale($query, $mode);

        $first = [];

        foreach ($query->get() as $row) {
            $first[(string) $row->grouped] = (int) $row->first_id;
        }

        return $first;
    }

    /**
     * @param  Collection<int, \stdClass>  $items
     */
    private function addOrder(\stdClass $order, Collection $items, bool $repeat): void
    {
        $auto = Money::fromRubles($order->auto_discount);
        $promo = Money::fromRubles($order->promo_discount);
        $manual = Money::fromRubles($order->manual_discount);
        // LP-33: the points are a discount (D-348).
        $points = Money::fromRubles($order->points_discount);
        $goods = max(0, Money::fromRubles($order->items_total) - $auto - $promo - $manual - $points);

        $bases = [];

        foreach ($items as $item) {
            $bases[(int) $item->id] = Money::fromRubles($item->total) - Money::fromRubles($item->auto_discount) - Money::fromRubles($item->promo_discount) - Money::fromRubles($item->points_discount);
        }

        // The revenue of the positions adds up to the «Товары» figure of the order.
        $shares = $this->allocator->allocate($bases, array_sum($bases) - $goods);

        $qty = 0;
        $costed = 0;
        $cost = 0;
        $seen = [];
        /** @var array<string, array<string, int>> $contracts */
        $contracts = [];

        foreach ($items as $item) {
            $line = $bases[(int) $item->id] - $shares[(int) $item->id];
            $count = (int) $item->qty;
            $qty += $count;

            $product = (int) $item->product_id;
            $variant = (int) $item->variant_id;
            $key = $product.':'.$variant;

            $row = $this->products[$key] ?? $this->emptyProduct($product, $variant);

            $row['orders_count'] += isset($seen[$key]) ? 0 : 1;
            $row['qty'] += $count;
            $row['goods_total'] += $line;
            $seen[$key] = true;

            // RP-05: a position without a purchase price is not a zero cost, it is left out of the margin.
            if ($item->cost_price !== null) {
                $lineCost = Money::fromRubles($item->cost_price) * $count;
                $row['costed_qty'] += $count;
                $row['costed_goods_total'] += $line;
                $row['cost_total'] += $lineCost;
                $costed += $line;
                $cost += $lineCost;
            }

            $this->products[$key] = $row;

            // CP-10: the cut «по договору» adds up the contract lines of the order by the name of their price list.
            if (($item->price_source ?? null) === PriceSource::Contract->value && $item->price_list_name !== null) {
                $name = (string) $item->price_list_name;
                $contracts[$name] ??= array_replace(array_fill_keys(self::METRICS, 0), ['orders_count' => 1]);
                $contracts[$name]['items_qty'] += $count;
                $contracts[$name]['goods_total'] += $line;
                $contracts[$name]['revenue'] += $line;

                if ($item->cost_price !== null) {
                    $contracts[$name]['costed_goods_total'] += $line;
                    $contracts[$name]['cost_total'] += Money::fromRubles($item->cost_price) * $count;
                }
            }
        }

        foreach ($contracts as $name => $metrics) {
            $this->add(ReportDimension::PriceSource, $this->part($name), $this->part($name), $metrics);
        }

        $values = [
            'orders_count' => 1,
            'items_qty' => $qty,
            'goods_total' => $goods,
            'discount_total' => $auto + $promo + $manual + $points,
            'delivery_total' => Money::fromRubles($order->delivery_price),
            'revenue' => Money::fromRubles($order->total),
            'costed_goods_total' => $costed,
            'cost_total' => $cost,
            // GC-33: how much of the sales of the day was paid with certificates; revenue and discounts do not change.
            'certificate_total' => Money::fromRubles($order->certificate_amount),
            'points_total' => $points,
        ] + array_fill_keys(self::METRICS, 0);

        $promoRow = [...$values, 'discount_total' => $promo];
        $this->addToCuts($order, $repeat, $values, $promoRow);

        // RP-04: the manual and the automatic discounts stay in «без промокода».
        if ($this->part($order->promo_code) !== '' && $manual + $auto + $points !== 0) {
            $this->add(ReportDimension::Promo, '', null, array_replace(array_fill_keys(self::METRICS, 0), ['discount_total' => $manual + $auto + $points]));
        }
    }

    /**
     * The rows of every cut an order belongs to. A sale and a return of the same order land in the same ones.
     *
     * @param  array<string, int>  $values
     * @param  array<string, int>  $promoValues  the row of the promo code: the discount of the code only (RP-11)
     */
    private function addToCuts(\stdClass $order, bool $repeat, array $values, array $promoValues): void
    {
        $source = $this->sourceKey($order);
        [$utmSource, $utmMedium, $campaign] = array_map($this->part(...), [$order->utm_source, $order->utm_medium, $order->utm_campaign]);
        $group = $order->customer_group_id !== null ? (string) $order->customer_group_id
            : ((string) $order->customer_group_name !== '' ? self::DELETED : '');
        $code = $this->part($order->promo_code);

        $this->add(ReportDimension::Total, '', null, $values);
        $this->add(ReportDimension::Channel, (string) $order->channel, null, $values);
        $this->add(ReportDimension::Source, $source[0], $source[1], $values);
        $this->add(ReportDimension::Campaign, $campaign === '' ? '' : implode(self::SEPARATOR, [$utmSource, $utmMedium, $campaign]), $campaign === '' ? null : $campaign, $values);
        $this->add(ReportDimension::Group, $group, $order->customer_group_name, $values);
        $this->add(ReportDimension::Manager, (string) $order->manager_id, null, $values);
        $this->add(ReportDimension::Payment, (string) $order->payment_status, null, $values);
        $this->add(ReportDimension::CustomerKind, $repeat ? 'repeat' : 'new', null, $values);

        // RP-11: a code row holds the discount of the code; the rest of the discounts stays in «без промокода».
        if ($code === '') {
            $this->add(ReportDimension::Promo, '', null, $values);
        } else {
            $this->add(ReportDimension::Promo, $code, $code, $promoValues);
        }
    }

    /**
     * @return array{0: string, 1: string|null} key and label of the «Источники» cut
     */
    private function sourceKey(\stdClass $order): array
    {
        if ($order->channel === OrderChannel::Manual->value) {
            $manual = $this->part($order->manual_source);

            return [self::MANUAL.$manual, $manual];
        }

        $source = $this->part($order->utm_source);
        $medium = $this->part($order->utm_medium);

        if ($source === '' && $medium === '') {
            return ['', null];
        }

        return [$source.self::SEPARATOR.$medium, trim($source.' / '.$medium, ' /')];
    }

    /** RP-06: one part of a key: without control characters (the separators among them) and cut to 100. */
    private function part(mixed $value): string
    {
        return mb_substr((string) preg_replace('/\p{Cc}+/u', '', (string) $value), 0, self::PART_LENGTH);
    }

    /**
     * @param  array<string, int>  $values
     */
    private function add(ReportDimension $dimension, string $key, ?string $label, array $values): void
    {
        $key = mb_substr($key, 0, self::KEY_LENGTH);
        $row = $this->sales[$dimension->value][$key] ?? ['label' => null] + array_fill_keys(self::METRICS, 0);

        foreach (self::METRICS as $metric) {
            $row[$metric] += $values[$metric];
        }

        if ($label !== null && $label !== '') {
            $row['label'] = mb_substr($label, 0, 255);
        }

        $this->sales[$dimension->value][$key] = $row;
    }

    private function labelManagers(): void
    {
        $ids = array_values(array_filter(array_keys($this->sales[ReportDimension::Manager->value] ?? []), fn (int|string $key): bool => (string) $key !== ''));

        if ($ids === []) {
            return;
        }

        foreach (DB::table('users')->whereIn('id', $ids)->pluck('name', 'id') as $id => $name) {
            $this->sales[ReportDimension::Manager->value][(string) $id]['label'] = mb_substr((string) $name, 0, 255);
        }
    }

    private function replace(string $day): void
    {
        $sales = [];

        foreach ($this->sales as $dimension => $rows) {
            foreach ($rows as $key => $row) {
                foreach (self::MONEY as $column) {
                    $row[$column] = Money::toRubles($row[$column]);
                }

                $sales[] = ['day' => $day, 'dimension' => $dimension, 'dim_key' => (string) $key, 'dim_hash' => sha1((string) $key)] + $row;
            }
        }

        $products = [];

        foreach ($this->products as $row) {
            foreach (self::PRODUCT_MONEY as $column) {
                $row[$column] = Money::toRubles($row[$column]);
            }

            $products[] = ['day' => $day] + $row;
        }

        DB::transaction(function () use ($day, $sales, $products): void {
            // Serialises two runs of the same day.
            DB::table('report_days')->where('day', $day)->lockForUpdate()->value('id');

            foreach (['report_daily_sales' => $sales, 'report_daily_products' => $products] as $table => $rows) {
                DB::table($table)->where('day', $day)->delete();

                foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }

            DB::table('report_days')->where('day', $day)->update(['computed_at' => now(), 'failed_attempts' => 0, 'retry_after' => null]);
            DB::table('report_days')->where('day', $day)->where('dirty_at', self::CLAIMED)->update(['dirty_at' => null]);
        }, 3);
    }
}
