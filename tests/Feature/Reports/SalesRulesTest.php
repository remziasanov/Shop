<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ReportDimension;
use App\Enums\ReportSaleMode;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ReportDailySale;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportQuery;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    reportSettings();
});

it('counts the statuses of the chosen sale mode (RP-02)', function (string $mode, array $counted): void {
    reportSettings(['report_sale_mode' => ReportSaleMode::from($mode)]);

    foreach ([OrderStatus::New, OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Shipped, OrderStatus::Completed, OrderStatus::Cancelled] as $status) {
        reportSale(attributes: ['status' => $status]);
        rebuildDay();
        expect(dayTotals()['orders'])->toBe(in_array($status->value, $counted, true) ? 1 : 0, $status->value);
        DB::table('order_items')->delete();
        DB::table('orders')->delete();
    }
})->with([
    ['placed', ['new', 'confirmed', 'ready', 'shipped', 'completed']],
    ['confirmed', ['confirmed', 'ready', 'shipped', 'completed']],
    ['completed', ['completed']],
]);

it('counts a bought reservation in every mode and never other reservations or inquiries (RP-02)', function (string $mode): void {
    reportSettings(['report_sale_mode' => ReportSaleMode::from($mode)]);
    reportSale(attributes: ['type' => OrderType::Reservation, 'status' => OrderStatus::Completed]);

    foreach ([OrderStatus::New, OrderStatus::Reserved, OrderStatus::Cancelled, OrderStatus::Expired] as $status) {
        reportSale(attributes: ['type' => OrderType::Reservation, 'status' => $status]);
    }

    reportSale(attributes: ['type' => OrderType::Inquiry, 'status' => OrderStatus::Completed]);
    reportSale(attributes: ['type' => OrderType::Inquiry, 'status' => OrderStatus::New]);
    rebuildDay();

    expect(dayTotals()['orders'])->toBe(1);
})->with(['placed', 'confirmed', 'completed']);

it('counts an order made from an inquiry once and drops deleted requests (RP-02)', function (): void {
    $inquiry = reportSale(attributes: ['type' => OrderType::Inquiry]);
    reportSale(attributes: ['source_order_id' => $inquiry->id]);
    $deleted = reportSale();
    app(OrderService::class)->delete($deleted, editAdmin());
    rebuildDay();

    expect(dayTotals()['orders'])->toBe(1);
});

it('puts a sale on the day it was created in the application time zone (RP-03)', function (): void {
    reportSale(at: '2026-03-09 23:59:59');
    reportSale(at: '2026-03-10 00:00:00');
    reportSale(at: '2026-03-10 23:59:59');
    reportSale(at: '2026-03-11 00:00:00');

    foreach (['2026-03-09', '2026-03-10', '2026-03-11'] as $day) {
        rebuildDay($day);
    }

    expect(dayTotals('2026-03-09')['orders'])->toBe(1)
        ->and(dayTotals('2026-03-10')['orders'])->toBe(2)
        ->and(dayTotals('2026-03-11')['orders'])->toBe(1);
});

it('sums weeks from Monday and calendar months from the daily rows (RP-03)', function (): void {
    foreach (['2026-02-28', '2026-03-01', '2026-03-02'] as $day) {
        reportSale(at: $day.' 10:00:00');
        rebuildDay($day);
    }

    $query = app(SalesReportQuery::class);
    $period = ReportPeriod::make('custom', '2026-02-23', '2026-03-08');

    expect(array_map(fn (array $m): int => $m['orders'], $query->series($period, 'week')['']))->toBe(['2026-02-23' => 2, '2026-03-02' => 1])
        ->and(array_map(fn (array $m): int => $m['orders'], $query->series($period, 'month')['']))->toBe(['2026-02-01' => 1, '2026-03-01' => 2]);
});

it('computes the figures in kopecks and keeps the positions equal to «Товары» (RP-04)', function (): void {
    reportSale(
        [['price' => '100.00', 'qty' => 1, 'promo_discount' => '10.00'], ['price' => '200.00', 'qty' => 2], ['price' => '33.33', 'qty' => 1]],
        ['promo_discount' => '10.00', 'manual_discount' => '1.00', 'promo_code' => 'SPRING', 'delivery_price' => '300.00'],
    );
    reportSale([['50.00', 1]]);
    rebuildDay();
    $totals = dayTotals();

    expect($totals['orders'])->toBe(2)
        ->and($totals['qty'])->toBe(5)
        ->and($totals['goods'])->toBe(53333 - 1100 + 5000)
        ->and($totals['discount'])->toBe(1100)
        ->and($totals['delivery'])->toBe(30000)
        ->and($totals['revenue'])->toBe($totals['goods'] + 30000);

    $positions = app(SalesReportQuery::class)->products(ReportPeriod::make('custom', '2026-03-10', '2026-03-10'), limit: 1000);
    expect(array_sum(array_column($positions, 'revenue')))->toBe($totals['goods']);
});

it('keeps every cut equal to the total of the day (RP-06, RP-11)', function (): void {
    reportSale(attributes: ['promo_code' => 'A', 'promo_discount' => '5.00', 'manual_discount' => '2.00', 'utm_source' => 'yandex', 'utm_medium' => 'cpc', 'utm_campaign' => 'spring']);
    $group = CustomerGroup::factory()->create(['name' => 'Опт']);
    reportSale(attributes: ['utm_source' => 'yandex', 'utm_medium' => 'cpc', 'manual_discount' => '3.00', 'customer_group_name' => 'Опт', 'customer_group_id' => $group->id]);
    reportSale(attributes: ['channel' => OrderChannel::Manual, 'manual_source' => 'Телефон']);
    rebuildDay();
    $totals = dayTotals();
    $query = app(SalesReportQuery::class);
    $period = ReportPeriod::make('custom', '2026-03-10', '2026-03-10');

    // RT-15: the «по причинам» cut holds returns only.
    foreach (array_filter(ReportDimension::cases(), fn (ReportDimension $d): bool => ! in_array($d, [ReportDimension::ReturnReason, ReportDimension::PriceSource], true)) as $dimension) {
        $rows = $query->rows($dimension, $period);

        foreach (['orders', 'revenue', 'discount', 'goods', 'delivery'] as $metric) {
            expect(array_sum(array_map(fn (array $row): int => $row['metrics'][$metric], $rows)))->toBe($totals[$metric], $dimension->value.' '.$metric);
        }
    }

    $labels = fn (ReportDimension $d): array => collect($query->rows($d, $period))->pluck('label')->sort()->values()->all();

    expect($labels(ReportDimension::Source))->toContain('yandex / cpc', __('reports.labels.manual_source', ['source' => 'Телефон']))
        ->and($labels(ReportDimension::Group))->toContain('Опт', __('reports.labels.guest'))
        ->and($labels(ReportDimension::Campaign))->toContain('spring', __('reports.labels.no_campaign'))
        ->and(collect($query->rows(ReportDimension::Promo, $period))->firstWhere('key', 'A')['metrics']['discount'])->toBe(500);

    $campaigns = $query->campaignsBySource($period);
    $source = collect($query->rows(ReportDimension::Source, $period))->firstWhere('label', 'yandex / cpc');
    expect($campaigns[$source['key']][0]['label'])->toBe('spring')
        ->and(SalesReportQuery::utm($source['key']))->toBe(['source' => 'yandex', 'medium' => 'cpc']);
});

it('keeps long UTM values apart within the key of 320 characters (RP-06)', function (): void {
    $long = str_repeat('я', 100);
    reportSale(attributes: ['utm_source' => $long, 'utm_medium' => $long, 'utm_campaign' => $long]);
    rebuildDay();

    $keys = DB::table('report_daily_sales')->whereIn('dimension', ['source', 'campaign'])->orderBy('dimension')->pluck('dim_key')->all();

    expect(array_map(mb_strlen(...), $keys))->toBe([302, 201]);
});

it('removes control characters from key parts, so different UTM values stay apart (RP-06)', function (): void {
    reportSale(attributes: ['utm_source' => 'a', 'utm_medium' => "b\x1Fc"]);
    reportSale(attributes: ['utm_source' => "a\x1Fb", 'utm_medium' => 'c']);
    reportSale(attributes: ['channel' => OrderChannel::Manual, 'manual_source' => "Тел\x1F\x1E"]);
    rebuildDay();

    $keys = DB::table('report_daily_sales')->where('dimension', 'source')->pluck('dim_key')->sort()->values()->all();

    expect($keys)->toBe(["\x1EТел", "a\x1Fbc", "ab\x1Fc"]);
});

it('gives a renamed group and manager their newest name and merges the deleted ones (RP-11)', function (): void {
    $group = CustomerGroup::factory()->create(['name' => 'Яблоко']);
    $gone = CustomerGroup::factory()->create(['name' => 'Старая']);
    $manager = User::factory()->create(['name' => 'Яна']);
    $period = ReportPeriod::make('custom', '2026-03-09', '2026-03-10');
    $query = app(SalesReportQuery::class);

    $first = reportSale(attributes: ['customer_group_id' => $group->id, 'customer_group_name' => 'Яблоко', 'manager_id' => $manager->id], at: '2026-03-09 10:00:00');
    reportSale(attributes: ['customer_group_id' => $gone->id, 'customer_group_name' => 'Старая'], at: '2026-03-09 11:00:00');
    rebuildDay('2026-03-09');

    $group->update(['name' => 'Арбуз']);
    $manager->update(['name' => 'Анна']);
    reportSale(attributes: ['customer_group_id' => $group->id, 'customer_group_name' => 'Арбуз', 'manager_id' => $manager->id]);
    // A day calculated after the deletion of a group holds its name without an id.
    reportSale(attributes: ['customer_group_id' => null, 'customer_group_name' => 'Старая']);
    $gone->delete();
    rebuildDay('2026-03-10');

    $groups = collect($query->rows(ReportDimension::Group, $period))->mapWithKeys(fn (array $row): array => [$row['label'] => $row['metrics']['orders']])->all();
    expect($groups)->toBe(['Арбуз' => 2, __('reports.labels.deleted_group') => 2])
        ->and(collect($query->rows(ReportDimension::Manager, $period))->pluck('label')->all())->toContain('Анна')->not->toContain('Яна');

    // The older day keeps the id, the day calculated after the deletion has none: both are one row.
    $manager->delete();
    rebuildDay('2026-03-10');
    $managers = collect($query->rows(ReportDimension::Manager, $period));

    expect($managers->pluck('label')->all())->toBe([__('reports.labels.no_manager')])
        ->and($managers[0]['metrics']['orders'])->toBe(4);
});

it('counts the margin only on positions with a purchase price (RP-05)', function (): void {
    $category = Category::factory()->create();
    $product = Product::factory()->create(['category_id' => $category->id, 'sku' => 'M-1']);
    reportSale([
        ['price' => '100.00', 'qty' => 2, 'cost_price' => '60.00', 'product_id' => $product->id],
        ['price' => '40.00', 'qty' => 1],
    ]);
    rebuildDay();
    $totals = dayTotals();

    expect($totals['goods'])->toBe(24000)
        ->and($totals['costed'])->toBe(20000)
        ->and($totals['cost'])->toBe(12000);

    $rows = app(SalesReportQuery::class)->products(ReportPeriod::make('custom', '2026-03-10', '2026-03-10'), 'margin');
    expect($rows[0]['sku'])->toBe('M-1')
        ->and($rows[0]['costed'] - $rows[0]['cost'])->toBe(8000)
        ->and($rows[1]['name'])->toBe(__('reports.labels.deleted_products'));
});

it('rolls the categories up to their parents (RP-10)', function (): void {
    $parent = Category::factory()->create(['name' => 'Мебель']);
    $child = Category::factory()->create(['name' => 'Стулья', 'parent_id' => $parent->id]);
    $product = Product::factory()->create(['category_id' => $child->id]);
    reportSale([['price' => '100.00', 'qty' => 3, 'product_id' => $product->id], ['price' => '10.00', 'qty' => 1]]);
    rebuildDay();
    $rows = collect(app(SalesReportQuery::class)->categories(ReportPeriod::make('custom', '2026-03-10', '2026-03-10')))->keyBy('name');

    expect($rows['Мебель']['revenue'])->toBe(30000)
        ->and($rows['Стулья']['revenue'])->toBe(30000)
        ->and($rows['Стулья']['parent_id'])->toBe($parent->id)
        ->and($rows[__('reports.labels.no_category')]['revenue'])->toBe(1000);
});

it('folds more than 200 values of a cut into «Прочие» (RP-11)', function (): void {
    ReportDailySale::factory()->count(203)->sequence(fn ($s): array => ['dim_key' => 'C'.$s->index, 'label' => 'C'.$s->index])
        ->create(['day' => '2026-03-10', 'dimension' => ReportDimension::Promo, 'revenue' => '1.00']);
    $query = app(SalesReportQuery::class);
    $rows = $query->limit($query->rows(ReportDimension::Promo, ReportPeriod::make('custom', '2026-03-10', '2026-03-10')));

    expect($rows)->toHaveCount(201)
        ->and($rows[200]['label'])->toBe(__('reports.labels.other'))
        ->and($rows[200]['metrics']['revenue'])->toBe(300);
});

it('tells new buyers from repeat ones by account and by phone (RP-13)', function (): void {
    $customer = Customer::factory()->create();
    reportSale(attributes: ['customer_id' => $customer->id, 'customer_phone' => '+79000000001'], at: '2026-03-01 10:00:00');
    reportSale(attributes: ['customer_id' => $customer->id, 'customer_phone' => '+79000000002']);
    reportSale(attributes: ['customer_phone' => '+79000000002']);
    reportSale(attributes: ['customer_phone' => '+79000000003']);
    // A cancelled earlier request does not make the next one a repeat; empty phones are not one buyer.
    reportSale(attributes: ['customer_phone' => '+79000000004', 'status' => OrderStatus::Cancelled]);
    reportSale(attributes: ['customer_phone' => '+79000000004']);
    reportSale(attributes: ['customer_phone' => '']);
    reportSale(attributes: ['customer_phone' => '']);
    rebuildDay();

    $rows = collect(app(SalesReportQuery::class)->rows(ReportDimension::CustomerKind, ReportPeriod::make('custom', '2026-03-10', '2026-03-10')))->keyBy('key');

    expect($rows['repeat']['metrics']['orders'])->toBe(2)
        ->and($rows['new']['metrics']['orders'])->toBe(4)
        ->and(json_encode(DB::table('report_daily_sales')->get()))->not->toContain('+7900');
});

it('does not take an unsaved cost snapshot for a zero (RP-05)', function (): void {
    reportSale();
    rebuildDay();

    expect(OrderItem::query()->whereNotNull('cost_price')->count())->toBe(0)
        ->and(dayTotals()['costed'])->toBe(0);
});
