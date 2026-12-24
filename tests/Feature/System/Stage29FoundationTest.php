<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\ReturnState;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Enums\SystemRole;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Filament\Pages\Settings\Sections\Warehouse\JournalTab;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\AdminAuditEntry;
use App\Models\DocumentSequence;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockJournalPruner;
use App\Services\Stock\StockService;
use App\Services\System\Cleanup;
use App\Services\System\EnvironmentChecker;
use App\Services\Users\PermissionRegistry;
use App\Settings\WarehouseSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/** @return array<string, mixed>|null */
function warehouseCheck(string $key): mixed
{
    return collect(app(EnvironmentChecker::class)->run())->firstWhere('key', $key);
}

function warehouseSettings(array $values): WarehouseSettings
{
    $settings = app(WarehouseSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

// ------------------------------------------------------------------ settings (NF-106)

// Part 2 of stage 29 makes the journal tab live; until then there is no page to open (R11).
$noJournalTab = fn (): bool => ! JournalTab::isLive();

it('has no settings page while no tab is live', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    expect(ManageWarehouseSettings::hasLiveTab())->toBeFalse()
        ->and(ManageWarehouseSettings::canAccess())->toBeFalse()
        ->and(ManageWarehouseSettings::shouldRegisterNavigation())->toBeFalse();
    $this->get(ManageWarehouseSettings::getUrl())->assertForbidden();
})->skip(fn (): bool => ManageWarehouseSettings::hasLiveTab(), 'a tab is live');

it('opens the settings page with the journal tab and journals a save (NF-106)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    expect(ManageWarehouseSettings::canAccess())->toBeTrue();
    $this->get(ManageWarehouseSettings::getUrl())->assertOk()->assertSee('Склад и возвраты');

    Livewire::test(ManageWarehouseSettings::class)
        ->fillForm(['journal_enabled' => true, 'journal_retention_months' => 36, 'adjustment_reasons' => ['Брак', ' ']])
        ->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(WarehouseSettings::class);

    $settings = app(WarehouseSettings::class);
    expect([$settings->journal_enabled, $settings->journal_retention_months, $settings->adjustment_reasons])->toBe([true, 36, ['Брак']])
        ->and($settings->receiving_enabled)->toBeFalse()
        ->and(AdminAuditEntry::query()->latest('id')->value('action'))->toBe(AuditAction::WarehouseSettingsChanged->value);
})->skip($noJournalTab, 'part 2 adds the journal screens');

it('refuses a term below three months and asks to confirm a shorter one (SJ-16)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageWarehouseSettings::class)->fillForm(['journal_retention_months' => 2])->call('save')
        ->assertHasFormErrors(['journal_retention_months']);

    StockMovement::factory()->create(['created_at' => now()->subMonths(12)]);

    Livewire::test(ManageWarehouseSettings::class)->fillForm(['journal_retention_months' => 6])->call('save')
        ->assertHasFormErrors(['journal_retention_confirm']);
    Livewire::test(ManageWarehouseSettings::class)->fillForm(['journal_retention_months' => 6, 'journal_retention_confirm' => true])
        ->call('save')->assertHasNoFormErrors();
    expect(JournalTab::MIN_RETENTION_MONTHS)->toBe(3);
})->skip($noJournalTab, 'part 2 adds the journal screens');

it('opens the settings page only with its rights (NF-107)', function (): void {
    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.update']));
    expect(ManageWarehouseSettings::canAccess())->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'settings.warehouse.view']));
    expect(ManageWarehouseSettings::canAccess())->toBeTrue()
        ->and(Livewire::test(ManageWarehouseSettings::class)->instance()->canEdit())->toBeFalse();
})->skip($noJournalTab, 'part 2 adds the journal screens');

// ------------------------------------------------------------------ rights (NF-107)

it('adds the rights and lets «Менеджер» prepare but not post', function (): void {
    $manager = Role::query()->where('code', SystemRole::Manager->value)->firstOrFail();
    $held = $manager->storedPermissions();

    expect($held)->toContain('stock_movements.view', 'stock_receipts.create', 'stocktakes.update', 'returns.view', 'returns.create')
        ->not->toContain('stock.adjust', 'stock_receipts.post', 'stocktakes.post', 'returns.post', 'stock_receipts.delete', 'stock_movements.export', 'settings.warehouse.update');

    foreach ([...PermissionRegistry::forSection('stock_movements'), ...PermissionRegistry::forSection('stock'), ...PermissionRegistry::forSection('stock_receipts'), ...PermissionRegistry::forSection('stocktakes'), ...PermissionRegistry::forSection('returns'), ...PermissionRegistry::forSection('settings.warehouse')] as $permission) {
        expect(PermissionRegistry::label($permission))->not->toContain('roles.');
    }

    foreach (AuditAction::cases() as $action) {
        expect($action->label())->not->toBe($action->value);
    }
});

it('grants only the missing rows to the system role and keeps a customised one', function (): void {
    $migration = require database_path('migrations/2026_12_26_100005_grant_manager_stage29_permissions.php');
    $manager = Role::query()->where('code', SystemRole::Manager->value)->firstOrFail();
    DB::table('role_permissions')->where('role_id', $manager->id)->where('permission', 'returns.view')->delete();
    DB::table('role_permissions')->insert(['role_id' => $manager->id, 'permission' => 'returns.post']);
    $custom = Role::factory()->create();

    $migration->up();
    $migration->up();

    $held = $manager->fresh()->storedPermissions();
    expect($held)->toContain('returns.view', 'returns.post')
        ->and(array_count_values($held)['returns.view'])->toBe(1)
        ->and($custom->fresh()->storedPermissions())->toBe([]);
});

// ------------------------------------------------------------------ tables, models, factories (NF-112)

it('has the columns with their defaults and seeds the document counters', function (): void {
    expect(Schema::hasColumns('orders', ['return_state', 'returned_amount']))->toBeTrue()
        ->and(Schema::hasColumns('order_items', ['returned_qty']))->toBeTrue()
        ->and(Schema::hasColumns('products', ['low_stock_threshold']))->toBeTrue()
        ->and(Schema::hasColumns('product_variants', ['low_stock_threshold']))->toBeTrue()
        ->and(Schema::hasColumns('report_daily_sales', ['returns_count', 'returns_delivery_total']))->toBeTrue()
        ->and(Schema::hasColumns('report_daily_products', ['returns_qty', 'returns_cost_total']))->toBeTrue()
        ->and(DocumentSequence::query()->orderBy('type')->pluck('type')->all())->toBe(['receipt', 'return', 'stocktake']);

    $order = Order::factory()->create()->fresh();
    $item = OrderItem::factory()->create()->fresh();
    expect([$order->return_state, $order->returned_amount, $item->returned_qty])->toBe([ReturnState::None, '0.00', 0])
        ->and(Product::factory()->create()->fresh()->low_stock_threshold)->toBeNull()
        ->and(ProductVariant::factory()->create(['low_stock_threshold' => 0])->fresh()->low_stock_threshold)->toBe(0);
});

it('creates every new model with its factory', function (): void {
    StockReceiptItem::factory()->create();
    StocktakeItem::factory()->create();
    OrderReturnItem::factory()->create();
    StockMovement::factory()->create();
    DocumentSequence::factory()->create();

    expect(StockReceipt::query()->first()->items)->toHaveCount(1)
        ->and(Stocktake::query()->first()->items)->toHaveCount(1)
        ->and(OrderReturn::query()->first()->items)->toHaveCount(1)
        ->and(StockMovement::query()->first()->reason)->toBe(StockMovementReason::Manual);
});

it('names every reason and document type in Russian', function (): void {
    foreach ([...StockMovementReason::cases(), ...StockDocumentType::cases()] as $case) {
        expect($case->label())->not->toContain('stock_journal.')
            ->and(strlen($case->value))->toBeLessThanOrEqual(24);
    }
});

// ------------------------------------------------------------------ retention (SJ-16)

it('prunes old rows in chunks by primary key and keeps the younger ones', function (): void {
    StockMovement::factory()->count(3)->create(['created_at' => now()->subMonths(30)]);
    $young = StockMovement::factory()->create(['created_at' => now()->subMonths(23)]);
    DB::enableQueryLog();

    expect(app(Cleanup::class)->run(microtime(true) + 30)['stock_movements'])->toBe(3)
        ->and(StockMovement::query()->pluck('id')->all())->toBe([$young->id]);

    $deletes = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_starts_with($sql, 'delete from') && str_contains($sql, 'stock_movements')));
    DB::disableQueryLog();
    expect($deletes)->toHaveCount(1)->and($deletes[0])->not->toContain('limit');
});

it('keeps everything with a term of zero and respects the deadline', function (): void {
    StockMovement::factory()->create(['created_at' => now()->subYears(10)]);
    expect(app(StockJournalPruner::class)->prune(microtime(true) - 1))->toBe(0);

    warehouseSettings(['journal_retention_months' => 0]);
    expect(app(StockJournalPruner::class)->prune(microtime(true) + 30))->toBe(0)
        ->and(StockMovement::query()->count())->toBe(1);
});

it('keeps the rows newer than the snapshot of an open stocktake (IV-04)', function (): void {
    Stocktake::factory()->create(['snapshot_at' => now()->subMonths(30)]);
    StockMovement::factory()->create(['created_at' => now()->subMonths(29)]);
    StockMovement::factory()->create(['created_at' => now()->subMonths(31)]);

    expect(app(StockJournalPruner::class)->prune(microtime(true) + 30))->toBe(1);
});

// ------------------------------------------------------------------ shop:doctor (NF-112)

it('reports the warehouse state in the environment check', function (): void {
    expect(warehouseCheck('warehouse')->value)->toBe(__('system.values.off'))
        ->and(warehouseCheck('stock_journal')->value)->toBe(__('system.values.journal_empty'))
        ->and(warehouseCheck('stocktake_open')->value)->toBe(__('system.values.no'))
        ->and(warehouseCheck('low_stock_digest')->value)->toBe(__('system.values.off'));

    $product = sellable(['stock_qty' => 3]);
    app(StockService::class)->setStock($product, 5, new StockContext);
    Stocktake::factory()->create(['number' => 'ИН-000001']);
    warehouseSettings(['journal_enabled' => true, 'low_stock_enabled' => true]);

    expect(warehouseCheck('warehouse')->value)->toBe('Журнал, Мало на складе')
        ->and(warehouseCheck('stock_journal')->value)->toContain('1')
        ->and(warehouseCheck('stock_journal_match')->value)->toBe(__('system.values.journal_match', ['checked' => 1]))
        ->and(warehouseCheck('stocktake_open')->value)->toContain('ИН-000001')
        ->and(warehouseCheck('low_stock_digest')->value)->toBe(__('system.values.never'));

    DB::table('products')->where('id', $product->id)->update(['stock_qty' => 99]);
    expect(warehouseCheck('stock_journal_match')->value)->toContain($product->sku);
});

// ------------------------------------------------------------------ nothing changes until switched on (NF-106)

it('adds no query of the new tables to the storefront and one journal INSERT to checkout', function (): void {
    sales(['stock_tracking' => true]);
    $product = sellable(['stock_qty' => 10]);
    $touched = function (Closure $work): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return array_values(array_filter($log, fn (string $sql): bool => (bool) preg_match('/stock_movements|stock_receipts|stocktake|order_return|document_sequences/', $sql)));
    };

    expect($touched(function () use ($product): void {
        $this->get(route('product.show', $product->slug))->assertOk();
        $this->get(route('cart'))->assertOk();
    }))->toBe([]);

    $statements = $touched(fn () => app(OrderService::class)->createFromCart(cartWith($product), checkoutData()));
    expect($statements)->toHaveCount(1)->and($statements[0])->toStartWith('insert into');

    $this->actingAs(User::factory()->admin()->create());
    $order = Order::query()->firstOrFail();
    expect($touched(function () use ($order): void {
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $this->get('/admin')->assertOk();
    }))->toBe([]);
});
