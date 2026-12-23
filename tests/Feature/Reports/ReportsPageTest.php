<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Enums\AuditAction;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\ReportSaleMode;
use App\Filament\Pages\SalesReports;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Widgets\SalesChartWidget;
use App\Filament\Widgets\SalesStatsWidget;
use App\Jobs\AssignOrderManagers;
use App\Jobs\BackfillOrderItemCosts;
use App\Jobs\ExportSalesReport;
use App\Jobs\RecalculateReportDays;
use App\Models\AdminAuditEntry;
use App\Models\Export;
use App\Models\Product;
use App\Models\ReportDailyProduct;
use App\Models\ReportDay;
use App\Models\User;
use App\Policies\ExportPolicy;
use App\Services\Export\ExportManager;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportQuery;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-15 12:00:00', config('app.timezone')));
    Storage::fake('local');
});

/**
 * A sale on 2026-03-10 with a recognisable customer and purchase price, calculated.
 */
function reportData(): void
{
    reportSettings();
    $product = Product::factory()->create(['name' => 'Кресло Отчётное', 'sku' => 'R-77']);
    reportSale(
        [['price' => '1000.00', 'qty' => 2, 'cost_price' => '617.00', 'product_id' => $product->id]],
        ['customer_name' => 'Пётр Секретов', 'customer_phone' => '+79991112233', 'customer_email' => 'secret@example.test', 'delivery_address' => 'ул. Тайная, 5'],
    );
    rebuildDay();
}

/**
 * @return array<string, list<list<mixed>>> sheet name => rows
 */
function reportFile(Export $export): array
{
    $reader = new Reader;
    $reader->open(Storage::disk('local')->path((string) $export->file_path));
    $sheets = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $sheets[$sheet->getName()][] = $row->toArray();
        }
    }

    $reader->close();

    return $sheets;
}

it('has no page, menu item or widget while the reports are off (RP-01)', function (): void {
    actingAs(User::factory()->admin()->create());

    expect(SalesReports::canAccess())->toBeFalse()
        ->and(SalesStatsWidget::canView())->toBeFalse();
    Livewire::test(SalesReports::class)->assertForbidden();
});

it('needs reports.view; the manager role has no report rights (RP-01, NF-82)', function (): void {
    reportData();
    actingAs(User::factory()->manager()->create());

    expect(SalesReports::canAccess())->toBeFalse()->and(SalesStatsWidget::canView())->toBeFalse();
    $this->get(SalesReports::getUrl())->assertForbidden();

    actingAs(staffWith(['reports.view']));
    $this->get(SalesReports::getUrl())->assertOk()->assertSee(__('reports.title'));
});

it('shows every tab with the figures of the period (RP-09, RP-10, RP-11, RP-13)', function (): void {
    reportData();
    actingAs(User::factory()->admin()->create());

    $page = Livewire::test(SalesReports::class)->assertSee(Money::format(200000))->assertSee(__('reports.metrics.average'));

    foreach (SalesReports::TABS as $tab) {
        $page->set('tab', $tab)->assertOk();
    }

    // The payments tab exists only while payment marks are on.
    $page->assertDontSee(__('reports.tabs.payments'));
    $page->set('tab', 'products')->assertSee('Кресло Отчётное')->assertSee('R-77')
        ->set('collapse', true)->assertSee('Кресло Отчётное')
        ->set('tab', 'customers')->assertSee(__('reports.labels.new'));
    $page->set('tab', 'channels')->assertSeeHtml('tableFilters%5Bchannel%5D%5Bvalue%5D=web');

    reportSettings(['payments_enabled' => true]);
    Livewire::test(SalesReports::class)->assertSee(__('reports.tabs.payments'));
});

it('keeps the period in the address and compares with the previous one (RP-09)', function (): void {
    reportData();
    actingAs(User::factory()->admin()->create());

    Livewire::withQueryParams(['period' => 'custom', 'from' => '2026-03-10', 'to' => '2026-03-10', 'compare' => true])
        ->test(SalesReports::class)
        ->assertSee('10.03.2026')
        ->assertSee(__('reports.labels.new_value'))
        ->set('period', 'today')
        ->assertSet('from', null)
        ->assertDontSee('10.03.2026 –');
});

it('sends no cost or margin without reports.margin (RP-05, NF-82)', function (): void {
    reportData();
    actingAs(staffWith(['reports.view', 'reports.export']));
    $page = Livewire::test(SalesReports::class)->set('sort', 'margin');

    foreach (SalesReports::TABS as $tab) {
        $page->set('tab', $tab);
        // Cost 1 234 ₽, margin 766 ₽.
        expect(mb_strtolower($page->html()))->not->toContain('марж')->not->toContain('себестоим')->not->toContain(Money::format(123400))->not->toContain(Money::format(76600));
    }

    actingAs(staffWith(['reports.view', 'reports.margin']));
    Livewire::test(SalesReports::class)->assertSee(__('reports.metrics.margin'))->assertSee(Money::format(76600))
        ->set('tab', 'products')->assertSee(Money::format(123400));
});

it('reads only the aggregates, within 15 queries per tab (RP-06, NF-84)', function (): void {
    reportData();
    reportSettings(['payments_enabled' => true]);
    actingAs(User::factory()->admin()->create());
    $page = Livewire::test(SalesReports::class)->set('compare', true)->set('period', 'year');

    foreach (SalesReports::TABS as $tab) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->set('tab', $tab);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        expect(count($queries))->toBeLessThanOrEqual(15, $tab.': '.implode("\n", $queries));
        expect(preg_grep('/\b(from|join)\s+["`]?(orders|order_items)["`]?\b/i', $queries))->toBe([], $tab);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(SalesChartWidget::class, ['from' => '2026-01-01', 'to' => '2026-03-15', 'granularity' => 'week'])->assertOk();
    expect(preg_grep('/\b(from|join)\s+["`]?(orders|order_items)["`]?\b/i', array_column(DB::getQueryLog(), 'query')))->toBe([]);
});

it('refreshes today at most once a minute and warns about a changed time zone (RP-03, RP-08)', function (): void {
    reportData();
    reportSettings(['reports_timezone' => 'Asia/Tomsk']);
    actingAs(User::factory()->admin()->create());
    Queue::fake();

    Livewire::test(SalesReports::class)
        ->assertSee('Asia/Tomsk')
        ->callAction('refresh')
        ->assertNotified(__('reports.notifications.refresh_queued'))
        ->callAction('refresh')
        ->assertNotified(__('reports.notifications.too_often'));

    Queue::assertPushed(RecalculateReportDays::class, 1);
    expect(ReportDay::query()->where('day', '2026-03-15')->value('dirty_at'))->not->toBeNull();
});

it('shows the sales of the aggregates on the dashboard (RP-15)', function (): void {
    reportData();
    actingAs(staffWith(['reports.view', 'dashboard.view']));

    expect(SalesStatsWidget::canView())->toBeTrue();
    Livewire::test(SalesStatsWidget::class)->assertSee(Money::format(200000))->assertSee(__('reports.dashboard.all'));

    reportSettings(['reports_dashboard' => false]);
    expect(SalesStatsWidget::canView())->toBeFalse();
});

it('exports the report from the aggregates with the totals of the page and no customer data (RP-14, NF-85)', function (): void {
    reportData();
    actingAs($admin = User::factory()->admin()->create());

    Livewire::test(SalesReports::class)->callAction('export')->assertNotified();
    $export = Export::query()->sole();
    $sheets = reportFile($export);
    $all = json_encode($sheets, JSON_UNESCAPED_UNICODE);

    expect($export->status)->toBe(ExportStatus::Completed)
        ->and($export->type)->toBe(ExportType::SalesReport)
        ->and($export->params['margin'])->toBeTrue()
        ->and(array_keys($sheets))->toBe(['Динамика', 'Товары', 'Категории', 'Каналы', 'Источники', 'Кампании', 'Группы', 'Промокоды', 'Менеджеры', 'Покупатели'])
        ->and($sheets['Динамика'])->toHaveCount(31)
        ->and(array_sum(array_column(array_slice($sheets['Динамика'], 1), 2)))->toEqual(2000)
        ->and($sheets['Товары'][1][0])->toBe('Кресло Отчётное')
        ->and($sheets['Динамика'][0])->toContain('Маржа')
        ->and($all)->not->toContain('Секретов')->not->toContain('79991112233')->not->toContain('secret@')->not->toContain('Тайная');

    reportSettings(['payments_enabled' => true]);
    $export = app(ExportManager::class)->request(ExportType::SalesReport, ['from' => '2026-03-01', 'to' => '2026-03-15', 'compare' => true], $admin);
    expect(array_keys(reportFile($export)))->toContain('Оплата')
        ->and(reportFile($export)['Динамика'][0])->toContain(__('reports.export.previous_revenue'));
});

it('writes money and percents as formatted numbers (RP-14)', function (): void {
    reportData();
    $export = app(ExportManager::class)->request(ExportType::SalesReport, ['from' => '2026-03-10', 'to' => '2026-03-10'], User::factory()->admin()->create());
    $sheets = reportFile($export);

    // Revenue, share and margin percent are numbers, not text.
    expect($sheets['Динамика'][1][2])->toEqual(2000)
        ->and($sheets['Товары'][1][6])->toEqual(1)
        ->and($sheets['Динамика'][1][10])->toEqualWithDelta(0.383, 0.0001);

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path((string) $export->file_path));
    $styles = (string) $zip->getFromName('xl/styles.xml');
    $zip->close();

    // «#,##0.00» is the built-in format 4.
    expect($styles)->toContain('numFmtId="4"')->toContain('formatCode="0.0%"');
});

it('walks all products of the file in batches, each exactly once (RP-14)', function (): void {
    foreach ([[1, 0], [1, 5], [1, 7], [2, 0], [3, 1]] as [$product, $variant]) {
        foreach (['2026-03-09', '2026-03-10'] as $day) {
            ReportDailyProduct::factory()->create(['day' => $day, 'product_id' => $product, 'variant_id' => $variant, 'qty' => 1]);
        }
    }

    $chunks = iterator_to_array(app(SalesReportQuery::class)->productChunks(ReportPeriod::make('custom', '2026-03-09', '2026-03-10'), 2), false);
    $rows = array_merge(...$chunks);

    expect(array_map(count(...), $chunks))->toBe([2, 2, 1])
        ->and(array_map(fn (array $row): string => $row['product_id'].':'.$row['variant_id'].':'.$row['qty'], $rows))->toBe(['1:0:2', '1:5:2', '1:7:2', '2:0:2', '3:1:2']);
});

it('needs reports.view to download a report file (NF-85)', function (): void {
    reportData();
    $user = staffWith(['reports.view', 'reports.export']);
    $export = app(ExportManager::class)->request(ExportType::SalesReport, ['from' => '2026-03-10', 'to' => '2026-03-10'], $user);

    expect((new ExportPolicy)->download($user, $export))->toBeTrue();

    $former = staffWith(['reports.export', 'exports.view']);
    $export->forceFill(['user_id' => $former->id])->save();
    expect((new ExportPolicy)->download($former, $export))->toBeFalse();
});

it('charts new and repeat buyers on «Покупатели» (RP-13)', function (): void {
    reportData();
    actingAs(User::factory()->admin()->create());

    Livewire::test(SalesReports::class)->set('tab', 'customers')->assertSeeLivewire(SalesChartWidget::class);
    Livewire::test(SalesChartWidget::class, ['from' => '2026-03-09', 'to' => '2026-03-10', 'granularity' => 'day', 'customers' => true])
        ->assertSee(__('reports.chart.customers'));
});

it('leaves cost and margin out of the file without reports.margin and closes margin files (RP-14, NF-82)', function (): void {
    reportData();
    $user = staffWith(['reports.view', 'reports.export']);

    // The flag sent by a caller is not trusted.
    $export = app(ExportManager::class)->request(ExportType::SalesReport, ['from' => '2026-03-10', 'to' => '2026-03-10', 'margin' => true], $user);
    $all = mb_strtolower((string) json_encode(reportFile($export), JSON_UNESCAPED_UNICODE));

    expect($export->params['margin'])->toBeFalse()
        ->and($all)->not->toContain('марж')->not->toContain('себестоим')->not->toContain('1234')
        ->and((new ExportPolicy)->download($user, $export))->toBeTrue();

    $full = app(ExportManager::class)->request(ExportType::SalesReport, ['from' => '2026-03-10', 'to' => '2026-03-10'], User::factory()->admin()->create());
    $full->forceFill(['user_id' => $user->id])->save();
    expect((new ExportPolicy)->download($user, $full))->toBeFalse();

    expect(fn () => app(ExportManager::class)->request(ExportType::SalesReport, [], staffWith(['reports.view'])))
        ->toThrow(AuthorizationException::class);
});

it('queues a big report (RP-14)', function (): void {
    reportData();
    config(['shop.export_sync_limit' => 0]);
    Queue::fake();

    $export = app(ExportManager::class)->request(ExportType::SalesReport, ['from' => '2026-03-10', 'to' => '2026-03-10'], User::factory()->admin()->create());

    expect($export->status)->toBe(ExportStatus::Queued);
    Queue::assertPushed(ExportSalesReport::class, fn (ExportSalesReport $job): bool => $job->timeout <= 40);
});

it('rebuilds on enabling and on a change of the sale mode, not on other saves (RP-08)', function (): void {
    actingAs(User::factory()->admin()->create());
    Queue::fake();

    Livewire::test(ManageOrderDeskSettings::class)->fillForm(['reports_dashboard' => false])->call('save')->assertHasNoFormErrors();
    Queue::assertNothingPushed();

    Livewire::test(ManageOrderDeskSettings::class)->fillForm(['reports_enabled' => true])->call('save')->assertHasNoFormErrors();
    Queue::assertPushed(RecalculateReportDays::class, 1);
    expect(ReportDay::query()->whereNotNull('dirty_at')->count())->toBeGreaterThan(0);

    Livewire::test(ManageOrderDeskSettings::class)->call('save');
    Queue::assertPushed(RecalculateReportDays::class, 1);

    // The unique lock of the faked job is still held; free it as the worker would.
    (new UniqueLock(app('cache.store')))->release(new RecalculateReportDays);
    Livewire::test(ManageOrderDeskSettings::class)->fillForm(['report_sale_mode' => ReportSaleMode::Completed->value])->call('save');
    Queue::assertPushed(RecalculateReportDays::class, 2);
});

it('runs the maintenance actions with their rights and records them (RP-05, RP-08, RP-12)', function (): void {
    reportData();
    actingAs(User::factory()->admin()->create());
    Queue::fake();
    $action = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('reportActions', schema: 'form');

    Livewire::test(ManageOrderDeskSettings::class)
        ->callAction($action('rebuildReports'))
        ->callAction($action('backfillCosts'))
        ->callAction($action('assignManagers'));

    Queue::assertPushed(RecalculateReportDays::class);
    Queue::assertPushed(BackfillOrderItemCosts::class);
    Queue::assertPushed(AssignOrderManagers::class);
    expect(AdminAuditEntry::query()->pluck('action')->all())->toContain(
        AuditAction::ReportsRebuildRequested->value, AuditAction::OrderCostsBackfillRequested->value, AuditAction::OrderManagersAssignRequested->value,
    );

    actingAs(staffWith(['settings.order_desk.view', 'settings.order_desk.update']));
    Livewire::test(ManageOrderDeskSettings::class)
        ->assertActionVisible($action('rebuildReports'))
        ->assertDontSee(__('reports.actions.backfill_costs'));

    actingAs(staffWith(['settings.order_desk.view']));
    Livewire::test(ManageOrderDeskSettings::class)
        ->assertDontSee(__('reports.actions.rebuild'))
        ->assertDontSee(__('reports.actions.assign_managers'));
});
