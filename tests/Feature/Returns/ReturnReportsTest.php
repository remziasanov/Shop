<?php

declare(strict_types=1);

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\ReportDimension;
use App\Filament\Pages\SalesReports;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\ReportDailyProduct;
use App\Models\ReportDailySale;
use App\Models\ReportDay;
use App\Services\Export\SalesReportExporter;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use App\Services\Returns\ReturnService;
use App\Settings\WarehouseSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/reports.php';
require_once __DIR__.'/../../Support/payments.php';

beforeEach(function (): void {
    reportSettings(['reports_enabled' => true]);
    returnsOn();
});

/** An order of 10 March, returned on a later day. */
function returnReportOrder(): Order
{
    $order = soldOrder([[sellable(), 2, '100.00', ['cost_price' => '40.00']], [sellable(), 1, '50.00', ['cost_price' => '20.00']]]);
    $order->forceFill(['created_at' => CarbonImmutable::parse('2026-03-10 12:00:00'), 'status' => OrderStatus::Completed])->save();

    return $order;
}

function returnAt(Order $order, array $lines, string $at, array $data = []): OrderReturn
{
    $return = returned($order, $lines, $data);
    $return->forceFill(['posted_at' => CarbonImmutable::parse($at)])->save();

    return $return;
}

it('adds no query and no figures to a shop that never posted a return (RT-16, NF-106)', function (): void {
    returnReportOrder();
    $queries = function (): array {
        app(SalesReportBuilder::class)->recalculate('2026-03-10');
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(SalesReportBuilder::class)->recalculate('2026-03-10');
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };

    $log = $queries();

    expect(preg_grep('/order_return/', $log))->toBe([])
        ->and(app(WarehouseSettings::class)->returns_used_at)->toBeNull()
        ->and((float) ReportDailySale::query()->sum('returns_goods_total'))->toBe(0.0);
});

it('takes a return from the revenue of its own day and keeps the sale of the order (RT-14)', function (): void {
    $order = returnReportOrder();
    returnAt($order, [0 => 1, 1 => ['qty' => 1, 'disposition' => 'write_off']], '2026-03-12 10:00:00');
    app(SalesReportBuilder::class)->recalculate('2026-03-10');
    app(SalesReportBuilder::class)->recalculate('2026-03-12');

    $sale = dayTotals('2026-03-10');
    $back = dayTotals('2026-03-12');

    expect([$sale['orders'], $sale['revenue'], $sale['returns']])->toBe([1, 25000, 0])
        ->and([$back['orders'], $back['returns'], $back['return_qty'], $back['return_goods']])->toBe([0, 1, 2, 15000])
        // Margin of the day is not touched; the cost comes back only for what went to the stock (RT-15).
        ->and([$back['return_costed'], $back['return_cost']])->toBe([15000, 4000]);
});

it('adds up to the day in every cut, the reason cut included (RT-14, RT-15)', function (): void {
    $first = returnReportOrder();
    $first->forceFill(['promo_code' => 'SPRING10', 'channel' => OrderChannel::Telegram, 'utm_source' => 'yandex', 'utm_medium' => 'cpc', 'utm_campaign' => 'spring'])->save();
    $second = returnReportOrder();
    returnAt($first, [0 => 1], '2026-03-12 10:00:00', ['delivery_refund' => '0']);
    returnAt($second, [1 => 1], '2026-03-12 11:00:00', ['reason' => 'defect']);
    app(SalesReportBuilder::class)->recalculate('2026-03-12');

    $query = app(SalesReportQuery::class);
    $period = ReportPeriod::make('custom', '2026-03-12', '2026-03-12');
    $totals = $query->totals($period);

    // CP-10: the cut of contract prices holds only the contract lines of the sales.
    foreach (array_filter(ReportDimension::cases(), fn (ReportDimension $d): bool => $d !== ReportDimension::PriceSource) as $dimension) {
        $rows = $query->rows($dimension, $period);

        foreach (['returns', 'return_qty', 'return_goods', 'return_delivery'] as $metric) {
            expect(array_sum(array_map(fn (array $row): int => $row['metrics'][$metric], $rows)))->toBe($totals[$metric], $dimension->value.' '.$metric);
        }
    }

    $reasons = collect($query->rows(ReportDimension::ReturnReason, $period))->keyBy('key');
    expect($reasons['not_suitable']['metrics']['restock_qty'])->toBe(1)
        ->and($reasons['defect']['metrics']['restock_qty'])->toBe(0)
        ->and((float) ReportDailyProduct::query()->where('day', '2026-03-12')->sum('returns_goods_total'))->toEqual($totals['return_goods'] / 100)
        ->and(collect($query->returnedProducts($period))->sum('returned'))->toBe(2)
        // A row with returns only is no sale in the product figures.
        ->and($query->products($period))->toBe([]);
});

it('marks the posting day, the day of the order and, on every later change of the order, both (RT-16)', function (): void {
    $order = returnReportOrder();
    $return = returned($order, [0 => 1]);
    $today = now()->format('Y-m-d');
    $marked = fn (): array => ReportDay::query()->whereNotNull('dirty_at')->orderBy('day')->get()->map(fn (ReportDay $d): string => substr((string) $d->getRawOriginal('day'), 0, 10))->all();

    expect($marked())->toContain('2026-03-10', $today);

    ReportDay::query()->update(['dirty_at' => null]);
    payments();
    pay($order->refresh(), 100, returnAdmin());
    expect($marked())->toContain('2026-03-10', $today);

    ReportDay::query()->update(['dirty_at' => null]);
    app(ReturnService::class)->cancel($return->id, 'x', $return->version, returnAdmin());
    expect($marked())->toContain('2026-03-10', $today);

    app(SalesReportBuilder::class)->recalculate($today);
    expect(dayTotals($today)['returns'])->toBe(0);
});

it('reads the returns of a day in chunks of at most five queries (RT-16)', function (): void {
    $order = returnReportOrder();
    returnAt($order, [0 => 1], '2026-03-12 10:00:00');
    DB::enableQueryLog();
    app(SalesReportBuilder::class)->recalculate('2026-03-12');
    $returnQueries = count(preg_grep('/order_return|from ["`]orders["`] where ["`]id["`] in/', array_column(DB::getQueryLog(), 'query')) ?: []);
    DB::disableQueryLog();

    // The chunk of returns, its lines and its orders; with customers the two first-sale lookups make five.
    expect($returnQueries)->toBeGreaterThan(0)->toBeLessThanOrEqual(5);
});

it('shows tiles, columns and the tab only once returns were used (RT-15, RT-16)', function (): void {
    $this->actingAs(returnAdmin());
    Livewire::test(SalesReports::class)->assertDontSee(__('reports.metrics.revenue_net'))->assertDontSee(__('reports.tabs.returns'));

    returned(soldOrder([[sellable(), 1, '100.00']]), [0 => 1]);
    app(SalesReportBuilder::class)->recalculate(now()->format('Y-m-d'));

    Livewire::test(SalesReports::class)->assertSee(__('reports.metrics.revenue_net'))->assertSee(__('reports.tabs.returns'))
        ->set('tab', 'returns')->assertSee(__('returns.reasons.not_suitable'));
});

it('writes the returns columns and sheet into the workbook, margin only with the right (RT-15)', function (): void {
    $order = returnReportOrder();
    returnAt($order, [0 => 1], '2026-03-10 13:00:00');
    app(SalesReportBuilder::class)->recalculate('2026-03-10');
    $path = sys_get_temp_dir().'/'.uniqid('rep-', true).'.xlsx';

    app(SalesReportExporter::class)->export(['from' => '2026-03-10', 'to' => '2026-03-10', 'margin' => false], $path);
    $sheets = returnsXlsx($path);
    @unlink($path);

    expect(implode('|', $sheets[__('reports.export.sheets.dynamics')][0]))->toContain(__('reports.metrics.revenue_net'))
        ->not->toContain(__('reports.metrics.margin_net'))
        ->and($sheets)->toHaveKey(__('reports.export.sheets.returns'));
});
