<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\StockDocumentStatus;
use App\Exceptions\SalesException;
use App\Filament\Pages\SalesReports;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Models\AdminAuditEntry;
use App\Services\Export\SalesReportExporter;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Reports\ReturnsUsedMark;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Returns\RefundMark;
use App\Settings\WarehouseSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\LaravelSettings\Events\SettingsLoaded;

require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/reports.php';

/*
 * RT-16: `returns_used_at` survives a posting that was rolled back. The settings cache has no lifetime, so a value left in
 * it by a rolled back transaction would hide returns from the reports after the next deploy.
 */

beforeEach(function (): void {
    config(['settings.cache.enabled' => true]);
    reportSettings(['reports_enabled' => true]);
    returnsOn();
});

/** What a new request after a deploy reads. */
function returnsUsedAfterDeploy(): ?string
{
    Cache::flush();
    app()->forgetInstance(WarehouseSettings::class);

    return app(WarehouseSettings::class)->returns_used_at;
}

function returnsUsedStored(): mixed
{
    return json_decode((string) DB::table('settings')->where('group', 'warehouse')->where('name', 'returns_used_at')->value('payload'), true);
}

it('records the first posting after a refused one, and the day of the report includes it (RT-16)', function (): void {
    payments();
    $admin = returnAdmin();
    $draft = draftReturn(soldOrder([[sellable(), 2, '100.00']]), [0 => 1], user: $admin);

    // Refused after the goods are back and the flag is written: nothing was paid.
    expect(fn () => postReturn($draft, $admin, new RefundMark))->toThrow(SalesException::class, __('returns.errors.nothing_to_refund'))
        ->and($draft->fresh()->status)->toBe(StockDocumentStatus::Draft)
        ->and(returnsUsedStored())->toBeNull()
        ->and(app(WarehouseSettings::class)->returns_used_at)->toBeNull();

    app()->forgetInstance(WarehouseSettings::class);
    expect(app(WarehouseSettings::class)->returns_used_at)->toBeNull();

    $posted = postReturn($draft, $admin);

    expect(returnsUsedStored())->not->toBeNull()
        ->and(app(WarehouseSettings::class)->returns_used_at)->not->toBeNull()
        ->and(returnsUsedAfterDeploy())->not->toBeNull();

    $day = $posted->posted_at->format('Y-m-d');
    app(SalesReportBuilder::class)->recalculate($day);
    expect(dayTotals($day)['returns'])->toBe(1);
});

it('records the flag when the posting is retried after a deadlock (RT-16, NF-110)', function (): void {
    $admin = returnAdmin();
    $product = sellable(['stock_qty' => 0]);
    $draft = draftReturn(soldOrder([[$product, 2, '100.00']]), [0 => 1], user: $admin);

    // A retry happens only for the outermost transaction: the fixtures are committed and removed afterwards.
    DB::commit();

    try {
        $attempts = 0;
        AdminAuditEntry::creating(function (AdminAuditEntry $entry) use (&$attempts): void {
            if ($entry->action === AuditAction::OrderReturnPosted->value && ++$attempts === 1) {
                throw new RuntimeException('Deadlock found when trying to get lock');
            }
        });

        postReturn($draft, $admin);

        expect($attempts)->toBe(2)
            ->and($draft->fresh()->status)->toBe(StockDocumentStatus::Posted)
            ->and($product->refresh()->stock_qty)->toBe(1)
            ->and(returnsUsedStored())->not->toBeNull()
            ->and(returnsUsedAfterDeploy())->not->toBeNull();
    } finally {
        AdminAuditEntry::flushEventListeners();
        Artisan::call('migrate:fresh');
    }
});

it('reads the stored row once for a report and leaves the settings cache alone (RT-16)', function (): void {
    $admin = returnAdmin();
    $posted = postReturn(draftReturn(soldOrder([[sellable(), 2, '100.00']]), [0 => 1], user: $admin), $admin);
    $day = $posted->posted_at->format('Y-m-d');
    // A new request with an empty cache: loading the group here would put what it read into the cache, and a posting
    // committing at that moment would keep the old empty value there.
    Cache::flush();
    app()->forgetInstance(WarehouseSettings::class);
    $loaded = [];
    Event::listen(SettingsLoaded::class, function (SettingsLoaded $event) use (&$loaded): void {
        $loaded[] = $event->settings::class;
    });
    DB::enableQueryLog();

    app(SalesReportBuilder::class)->recalculate($day);

    $reads = array_filter(DB::getQueryLog(), fn (array $q): bool => in_array('warehouse', $q['bindings'], true));
    expect(dayTotals($day)['returns'])->toBe(1)
        ->and($reads)->toHaveCount(1)
        ->and($loaded)->not->toContain(WarehouseSettings::class);
});

it('shows returns on the page, in the export and in the marked days from the stored row, not the cache (RT-16)', function (): void {
    $admin = returnAdmin();
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $posted = postReturn(draftReturn($order, [0 => 1], user: $admin), $admin);
    DB::table('order_returns')->where('id', $posted->id)->update(['posted_at' => '2020-03-05 10:00:00']);
    $stored = DB::table('settings')->where('group', 'warehouse')->where('name', 'returns_used_at');
    $payload = $stored->value('payload');

    // A new request with an empty value left in the cache.
    Cache::flush();
    app()->forgetInstance(WarehouseSettings::class);
    $stored->update(['payload' => 'null']);
    expect(app(WarehouseSettings::class)->returns_used_at)->toBeNull();
    $stored->update(['payload' => $payload]);
    app()->forgetScopedInstances();
    DB::flushQueryLog();
    DB::enableQueryLog();

    app(ReportDirtyDays::class)->markOrder($order->refresh());
    app(ReportDirtyDays::class)->markOrder($order);

    $reads = array_filter(DB::getQueryLog(), fn (array $q): bool => in_array('returns_used_at', $q['bindings'], true));
    expect(DB::table('report_days')->where('day', '2020-03-05')->exists())->toBeTrue()->and($reads)->toHaveCount(1);
    $this->actingAs($admin)->get(SalesReports::getUrl())->assertOk()->assertSee(__('reports.tabs.returns'));

    $path = sys_get_temp_dir().'/'.uniqid('s-', true).'.xlsx';
    app(SalesReportExporter::class)->export(['from' => now()->format('Y-m-d'), 'to' => now()->format('Y-m-d'), 'margin' => false], $path);
    $sheets = array_keys(returnsXlsx($path));
    @unlink($path);

    expect($sheets)->toContain(__('reports.export.sheets.returns'));
});

/** The object a request holds when it read the settings before the first posting. */
function staleWarehouseSettings(): WarehouseSettings
{
    app()->forgetInstance(WarehouseSettings::class);
    $stale = app(WarehouseSettings::class);
    expect($stale->returns_used_at)->toBeNull();
    app()->forgetInstance(WarehouseSettings::class);

    return $stale;
}

it('keeps the mark when settings loaded before the first posting are saved (RT-16)', function (): void {
    $admin = returnAdmin();
    $draft = draftReturn(soldOrder([[sellable(), 2, '100.00']]), [0 => 1], user: $admin);
    $stale = staleWarehouseSettings();
    postReturn($draft, $admin);
    $mark = returnsUsedStored();

    $stale->returns_warn_days = 30;
    $stale->save();
    app()->forgetScopedInstances();

    expect($mark)->not->toBeNull()
        ->and(returnsUsedStored())->toBe($mark)
        ->and($stale->returns_used_at)->toBe($mark)
        ->and(app(ReturnsUsedMark::class)->used())->toBeTrue()
        ->and(app(WarehouseSettings::class)->returns_warn_days)->toBe(30)
        // The save refreshed the settings cache with the stored value.
        ->and(app(WarehouseSettings::class)->returns_used_at)->toBe($mark)
        ->and(returnsUsedAfterDeploy())->toBe($mark);
});

it('keeps the mark when the settings page saves an object loaded before the first posting (RT-16)', function (): void {
    $admin = returnAdmin();
    $draft = draftReturn(soldOrder([[sellable(), 2, '100.00']]), [0 => 1], user: $admin);
    $stale = staleWarehouseSettings();
    $this->actingAs($admin);
    $page = Livewire::test(ManageWarehouseSettings::class);
    postReturn($draft, $admin);
    $mark = returnsUsedStored();
    app()->instance(WarehouseSettings::class, $stale);

    $page->fillForm(['returns_warn_days' => 45])->call('save')->assertHasNoFormErrors();

    expect($mark)->not->toBeNull()
        ->and($stale->returns_warn_days)->toBe(45)
        ->and(returnsUsedStored())->toBe($mark);
});

it('locks the mark by its settings migration and unlocks it on the way down (RT-16, NF-10)', function (): void {
    $locked = fn (): bool => (bool) DB::table('settings')->where('group', 'warehouse')->where('name', 'returns_used_at')->value('locked');
    $migration = require database_path('settings/2027_01_26_000001_lock_returns_used_at.php');
    expect($locked())->toBeTrue();

    $migration->down();
    expect($locked())->toBeFalse();

    $migration->up();
    expect($locked())->toBeTrue()
        ->and(DB::table('settings')->where('group', 'warehouse')->where('locked', true)->count())->toBe(1);
});
