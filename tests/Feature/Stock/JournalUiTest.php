<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\StockMovementReason;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\RelationManagers\StockMovementsRelationManager;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\StockMovements\Tables\StockMovementsTable;
use App\Models\AdminAuditEntry;
use App\Models\Export;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Export\StockMovementsExporter;
use App\Services\Import\ImportReader;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockMovementQuery;
use App\Services\Stock\StockMovementSummary;
use App\Services\Stock\StockService;
use App\Settings\WarehouseSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    sales(['stock_tracking' => true]);
    Storage::fake(ExportManager::DISK);
});

function adminUser(): User
{
    return User::factory()->admin()->create(['name' => 'Админ Склада']);
}

function journalOn(): void
{
    warehouse(['journal_enabled' => true]);
}

/** @return list<array<int, string|null>> */
function exportRows(Export $export): array
{
    return array_values(iterator_to_array((new ImportReader)->open(Storage::disk(ExportManager::DISK)->path((string) $export->file_path))));
}

// ------------------------------------------------------------------ SJ-10, SJ-17

it('hides the whole interface while the switch is off and answers 404 (SJ-10)', function (): void {
    $this->actingAs(adminUser());
    $product = sellable(['stock_qty' => 3]);
    app(StockService::class)->setStock($product, 5);

    expect(StockMovementResource::canAccess())->toBeFalse()
        ->and(StockMovementsRelationManager::canViewForRecord($product, EditProduct::class))->toBeFalse()
        ->and(StockMovement::query()->count())->toBe(1);
    $this->get(StockMovementResource::getUrl('index'))->assertNotFound();
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertActionHidden('adjustStock');

    journalOn();

    $this->get(StockMovementResource::getUrl('index'))->assertOk()->assertSee($product->sku)->assertSee('История ведётся с');
    expect(StockMovementsRelationManager::canViewForRecord($product, EditProduct::class))->toBeTrue();
});

it('needs the rights for the page, the export and the adjustment (SJ-17)', function (): void {
    journalOn();
    $product = sellable(['stock_qty' => 3]);

    $this->actingAs(staffWith(['dashboard.view', 'products.view']));
    $this->get(StockMovementResource::getUrl('index'))->assertForbidden();
    expect(StockMovementsRelationManager::canViewForRecord($product, EditProduct::class))->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'stock_movements.view', 'products.view', 'products.update']));
    Livewire::test(ListStockMovements::class)->assertOk()->assertActionHidden('adjustStock')->assertActionHidden('exportMovements');

    // stock.adjust alone is not enough: products.update is needed too.
    $this->actingAs(staffWith(['stock_movements.view', 'stock.adjust', 'stock_movements.export']));
    Livewire::test(ListStockMovements::class)->assertActionHidden('adjustStock')->assertActionVisible('exportMovements');

    $this->actingAs(staffWith(['stock_movements.view', 'stock.adjust', 'products.view', 'products.update']));
    Livewire::test(ListStockMovements::class)->assertActionVisible('adjustStock');
});

// ------------------------------------------------------------------ SJ-11

it('adjusts from the card: «изменить на» and «установить», with a comment and an audit entry (SJ-11, SJ-17)', function (): void {
    journalOn();
    $user = adminUser();
    $this->actingAs($user);
    $product = sellable(['stock_qty' => 10]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->callAction('adjustStock', ['mode' => 'change', 'value' => -3, 'reason' => 'Брак', 'comment' => 'скол'])
        ->assertHasNoActionErrors();

    expect($product->fresh()->stock_qty)->toBe(7);
    $row = movements($product)->last();
    expect([$row->reason, $row->stock_before, $row->stock_after, $row->comment, $row->user_id])
        ->toBe([StockMovementReason::Adjustment, 10, 7, 'Брак: скол', $user->id]);
    $entry = AdminAuditEntry::query()->where('action', AuditAction::StockAdjusted->value)->firstOrFail();
    expect($entry->subject_id)->toBe($product->id)->and($entry->data)->toEqual(['before' => 10, 'after' => 7, 'reason' => 'Брак']);

    Livewire::test(ListStockMovements::class)->callAction('adjustStock', ['unit' => 'p:'.$product->id, 'mode' => 'set', 'value' => 4, 'reason' => 'Пересчёт']);
    expect($product->fresh()->stock_qty)->toBe(4);
});

it('refuses a negative result, «Другое» without a comment and an unknown reason (SJ-11)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $product = sellable(['stock_qty' => 2]);
    $page = fn () => Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);

    $page()->callAction('adjustStock', ['mode' => 'change', 'value' => -3, 'reason' => 'Брак']);
    $page()->callAction('adjustStock', ['mode' => 'change', 'value' => 1, 'reason' => 'Другое'])->assertHasActionErrors(['comment']);
    $page()->callAction('adjustStock', ['mode' => 'change', 'value' => 1, 'reason' => 'Выдумка'])->assertHasActionErrors(['reason']);

    expect($product->fresh()->stock_qty)->toBe(2)->and(StockMovement::query()->count())->toBe(0);
});

it('applies «изменить на» to the stock read under the lock, not to what the form showed (SJ-11)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $product = sellable(['stock_qty' => 10]);
    $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);

    app(StockService::class)->setStock($product->fresh(), 6); // sold meanwhile
    $page->callAction('adjustStock', ['mode' => 'change', 'value' => 2, 'reason' => 'Пересчёт']);

    expect($product->fresh()->stock_qty)->toBe(8);
});

it('adjusts a variant from its row and offers no action for an untracked unit (SJ-11, SJ-12)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $color = optionWith('Цвет', ['Красный', 'Синий']);
    $card = variantCard([], $color);
    $red = variantOf($card, [$color->values[0]], ['stock_qty' => 5]);
    $blue = variantOf($card, [$color->values[1]], ['stock_qty' => null]);

    Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $card->fresh(), 'pageClass' => EditProduct::class])
        ->assertTableActionVisible('adjustStock', $red)
        ->assertTableActionHidden('adjustStock', $blue)
        ->assertTableActionHasUrl('history', ProductResource::getUrl('edit', ['record' => $card, 'relation' => 'movements', 'history_variant' => $red->id]), $red)
        ->callTableAction('adjustStock', $red, ['mode' => 'change', 'value' => 1, 'reason' => 'Пересчёт']);

    $row = movements($card, $red)->last();
    expect($red->fresh()->stock_qty)->toBe(6)->and($row->variant_label)->toContain('Красный');
});

// ------------------------------------------------------------------ SJ-12, SJ-14

it('shows the history of a card with its variant filter and the 30 days summary (SJ-12, SJ-14)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $color = optionWith('Цвет', ['Красный', 'Синий']);
    $card = variantCard([], $color);
    $red = variantOf($card, [$color->values[0]], ['stock_qty' => 5]);
    $blue = variantOf($card, [$color->values[1]], ['stock_qty' => 5]);
    app(StockService::class)->setStock($red->fresh(), 8);
    app(StockService::class)->setStock($blue->fresh(), 1);

    $rows = movements($card);
    $manager = Livewire::test(StockMovementsRelationManager::class, ['ownerRecord' => $card->fresh(), 'pageClass' => EditProduct::class])
        ->assertCanSeeTableRecords($rows->reverse(), inOrder: true)
        ->filterTable('variant_id', $red->id)
        ->assertCanSeeTableRecords($rows->where('variant_id', $red->id))
        ->assertCanNotSeeTableRecords($rows->where('variant_id', $blue->id));

    $manager->assertSee('За 30 дней');

    Livewire::withQueryParams(['history_variant' => $blue->id])
        ->test(StockMovementsRelationManager::class, ['ownerRecord' => $card->fresh(), 'pageClass' => EditProduct::class])
        ->assertCanSeeTableRecords($rows->where('variant_id', $blue->id))
        ->assertCanNotSeeTableRecords($rows->where('variant_id', $red->id));
});

it('sums the last 30 days by group of reasons (SJ-14)', function (): void {
    $product = sellable(['stock_qty' => 10]);
    $row = fn (StockMovementReason $reason, int $delta, int $daysAgo = 0) => StockMovement::factory()->create([
        'product_id' => $product->id, 'reason' => $reason, 'stock_delta' => $delta, 'created_at' => now()->subDays($daysAgo),
    ]);
    $row(StockMovementReason::Receiving, 10);
    $row(StockMovementReason::OrderCancelled, 2);
    $row(StockMovementReason::OrderCreated, -4);
    $row(StockMovementReason::ReceivingCancelled, -1);
    $row(StockMovementReason::Adjustment, -3);
    $row(StockMovementReason::Import, 5);
    $row(StockMovementReason::Receiving, 100, 31);

    expect(app(StockMovementSummary::class)->forProduct($product->id))->toBe(['incoming' => 12, 'outgoing' => -5, 'corrections' => 2]);
});

it('links a document only for those who may see it (SJ-12)', function (): void {
    journalOn();
    $product = sellable(['stock_qty' => 10]);
    $order = app(OrderService::class)->createFromCart(cartWith($product), checkoutData());
    $movement = movements($product)->last();

    $this->actingAs(staffWith(['stock_movements.view', 'orders.view']));
    expect(StockMovementsTable::documentUrl($movement))->toContain('/orders/'.$order->getRouteKey());

    $this->actingAs(staffWith(['stock_movements.view']));
    expect(StockMovementsTable::documentUrl($movement))->toBeNull()
        ->and($movement->documentTitle())->toContain($order->number);
});

// ------------------------------------------------------------------ SJ-13

it('always has a period: 7 days by default, never more than 366 (SJ-13)', function (): void {
    $today = now()->toDateString();

    expect(StockMovementQuery::period([]))->toBe(['from' => now()->subDays(6)->toDateString(), 'until' => $today])
        ->and(StockMovementQuery::period(['preset' => 'yesterday']))->toBe(['from' => now()->subDay()->toDateString(), 'until' => now()->subDay()->toDateString()])
        ->and(StockMovementQuery::period(['preset' => 'custom', 'from' => '2000-01-01', 'until' => '2026-03-01']))->toBe(['from' => '2025-03-01', 'until' => '2026-03-01'])
        ->and(StockMovementQuery::period(['preset' => 'custom']))->toBe(['from' => now()->subDays(6)->toDateString(), 'until' => $today]);
});

it('filters and searches the global journal (SJ-13)', function (): void {
    journalOn();
    $user = adminUser();
    $this->actingAs($user);
    $a = sellable(['sku' => 'AAA-1', 'stock_qty' => 10]);
    $b = sellable(['sku' => 'BBB-2', 'stock_qty' => 10]);
    app(StockService::class)->setStock($a->fresh(), 15);
    app(StockService::class)->adjust($b->fresh(), -2);
    $old = StockMovement::factory()->create(['sku' => 'AAA-OLD', 'created_at' => now()->subDays(20)]);
    $up = movements($a)->first();
    $down = movements($b)->first();

    Livewire::test(ListStockMovements::class)
        ->assertCanSeeTableRecords([$up, $down])->assertCanNotSeeTableRecords([$old])
        ->filterTable('reason', [StockMovementReason::Adjustment->value])->assertCanSeeTableRecords([$down])->assertCanNotSeeTableRecords([$up])
        ->resetTableFilters()
        ->filterTable('direction', 'up')->assertCanSeeTableRecords([$up])->assertCanNotSeeTableRecords([$down])
        ->resetTableFilters()
        ->filterTable('change', 'reserve')->assertCanNotSeeTableRecords([$up, $down])
        ->resetTableFilters()
        ->filterTable('user_id', $user->id)->assertCanSeeTableRecords([$down])
        ->resetTableFilters()
        ->filterTable('period', ['preset' => '30d'])->assertCanSeeTableRecords([$old])
        ->searchTable('AAA')->assertCanSeeTableRecords([$up, $old])->assertCanNotSeeTableRecords([$down])
        ->searchTable('AA-1')->assertCanNotSeeTableRecords([$up])
        ->searchTable('A%')->assertCanNotSeeTableRecords([$up, $down, $old]);
});

it('finds rows by the number of the document and keeps deleted products readable (SJ-13)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $product = sellable(['stock_qty' => 10]);
    $order = app(OrderService::class)->createFromCart(cartWith($product), checkoutData());
    $row = movements($product)->first();
    $product->forceDelete();

    Livewire::test(ListStockMovements::class)->searchTable($order->number)->assertCanSeeTableRecords([$row->fresh()]);
    expect($row->fresh()->sku)->toBe($product->sku);
});

it('opens a page with at most 8 queries and no total count (SJ-13, NF-109)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $product = sellable(['stock_qty' => 10]);
    foreach (range(1, 30) as $qty) {
        app(StockService::class)->setStock($product->fresh(), $qty + 10);
    }
    Livewire::test(ListStockMovements::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListStockMovements::class)->assertOk();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect(count($queries))->toBeLessThanOrEqual(8, implode("\n", $queries))
        ->and(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'stock_movements')))->toBe([]);
});

// ------------------------------------------------------------------ SJ-15

it('downloads the journal by the filters, without customer data (SJ-15)', function (): void {
    journalOn();
    $user = adminUser();
    $this->actingAs($user);
    $product = sellable(['stock_qty' => 10]);
    app(OrderService::class)->createFromCart(cartWith($product), checkoutData());
    app(StockService::class)->adjust($product->fresh(), 2, context: StockContext::by($user)->withComment('=HYPERLINK("x")'));

    Livewire::test(ListStockMovements::class)->callAction('exportMovements')->assertHasNoActionErrors();

    $export = Export::query()->where('type', ExportType::StockMovements)->firstOrFail();
    $rows = exportRows($export);
    $flat = json_encode($rows, JSON_UNESCAPED_UNICODE);
    expect($export->status)->toBe(ExportStatus::Completed)->and($export->rows)->toBe(2)->and($rows)->toHaveCount(3)
        ->and($rows[0])->toContain('Артикул', 'Изменение', 'Доступно')
        ->and($rows[1][8])->toBe('-1')
        ->and($flat)->toContain($product->sku, "'=HYPERLINK")
        ->and($flat)->not->toContain('Иван')->not->toContain('ivan@example.com')->not->toContain('123-45-67');
});

it('builds a large export in the queue step by step (SJ-15, NF-108)', function (): void {
    journalOn();
    config(['shop.export_sync_limit' => 2]);
    $user = adminUser();
    $this->actingAs($user);
    $product = sellable(['stock_qty' => 1]);
    StockMovement::factory()->count(StockMovementsExporter::CHUNK + 5)->create(['product_id' => $product->id]);

    $export = app(ExportManager::class)->request(ExportType::StockMovements, ['product_id' => $product->id], $user);

    expect($export->fresh()->status)->toBe(ExportStatus::Completed)->and($export->fresh()->rows)->toBe(StockMovementsExporter::CHUNK + 5)
        ->and(exportRows($export->fresh()))->toHaveCount(StockMovementsExporter::CHUNK + 6)
        ->and(Storage::disk(ExportManager::DISK)->files('exports/'.$export->id))->toHaveCount(1);
});

it('lets only those with the right download a journal export (SJ-15, SJ-17)', function (): void {
    journalOn();
    $owner = staffWith(['stock_movements.view', 'stock_movements.export']);
    $export = Export::factory()->create(['user_id' => $owner->id, 'type' => ExportType::StockMovements]);

    expect($owner->can('download', $export))->toBeTrue()
        ->and(staffWith(['stock_movements.view', 'exports.view'])->can('download', $export))->toBeFalse();

    $this->actingAs(staffWith(['stock_movements.view']));
    expect(fn () => app(ExportManager::class)->request(ExportType::StockMovements, [], staffWith(['stock_movements.view'])))
        ->toThrow(AuthorizationException::class);
});

// ------------------------------------------------------------------ review of PR #89

it('keeps a row whose id is higher but whose time is earlier, in the list and in the file (SJ-13, SJ-15)', function (): void {
    journalOn();
    $user = adminUser();
    $this->actingAs($user);
    $product = sellable();
    StockMovement::factory()->count(StockMovementsExporter::CHUNK + 1)->create(['product_id' => $product->id, 'created_at' => now()]);
    // A clock set back: the newest id, the oldest time of the day.
    $late = StockMovement::factory()->create(['product_id' => $product->id, 'created_at' => now()->startOfDay()]);
    $params = StockMovementQuery::period(['preset' => 'today']);

    expect(StockMovementQuery::apply(StockMovement::query(), $params)->count())->toBe(StockMovementsExporter::CHUNK + 2);
    Livewire::test(ListStockMovements::class)->filterTable('period', ['preset' => 'today'])
        ->searchTable('')->assertCanNotSeeTableRecords([$late]);

    $export = app(ExportManager::class)->request(ExportType::StockMovements, $params, $user);
    expect($export->fresh()->rows)->toBe(StockMovementsExporter::CHUNK + 2)
        ->and(exportRows($export->fresh()))->toHaveCount(StockMovementsExporter::CHUNK + 3);
});

it('lists a period by time, newest first (SJ-13)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $late = StockMovement::factory()->create(['created_at' => now()->subHours(1)]);
    $early = StockMovement::factory()->create(['created_at' => now()->subDays(2)]);
    $newest = StockMovement::factory()->create(['created_at' => now()]);

    Livewire::test(ListStockMovements::class)->assertCanSeeTableRecords([$newest, $late, $early], inOrder: true);
});

it('does not give out a journal file once the journal is switched off (SJ-10)', function (): void {
    journalOn();
    $owner = staffWith(['stock_movements.view', 'stock_movements.export']);
    $export = Export::factory()->create(['user_id' => $owner->id, 'type' => ExportType::StockMovements]);
    expect($owner->can('download', $export))->toBeTrue();

    warehouse(['journal_enabled' => false]);
    expect($owner->can('download', $export))->toBeFalse()->and(adminUser()->can('download', $export))->toBeFalse();
});

it('keeps the required comment on the chosen reason after a rename (SJ-11)', function (): void {
    journalOn();
    $this->actingAs(adminUser());
    $product = sellable(['stock_qty' => 5]);
    $adjust = fn (string $reason) => Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->callAction('adjustStock', ['mode' => 'change', 'value' => 1, 'reason' => $reason]);

    // Renaming the marked reason without choosing it again is refused.
    Livewire::test(ManageWarehouseSettings::class)
        ->fillForm(['adjustment_reasons' => ['Брак', 'Иное']])->call('save')->assertHasFormErrors(['adjustment_comment_reason']);
    Livewire::test(ManageWarehouseSettings::class)
        ->fillForm(['adjustment_reasons' => ['Брак', 'Иное'], 'adjustment_comment_reason' => 'Иное'])->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(WarehouseSettings::class);

    $adjust('Иное')->assertHasActionErrors(['comment']);
    $adjust('Брак')->assertHasNoActionErrors();
    expect($product->fresh()->stock_qty)->toBe(6);
});

it('loses no row and repeats none when many share one time (SJ-13, SJ-15)', function (): void {
    journalOn();
    $user = adminUser();
    $this->actingAs($user);
    $product = sellable();
    $total = StockMovementsExporter::CHUNK + 30;
    StockMovement::factory()->count($total)->sequence(fn ($sequence): array => ['comment' => 'r'.$sequence->index])
        ->create(['product_id' => $product->id, 'created_at' => now()->startOfMinute()]);
    $params = StockMovementQuery::period(['preset' => 'today']);
    expect(StockMovementQuery::byTime($params))->toBeTrue();

    $export = app(ExportManager::class)->request(ExportType::StockMovements, $params, $user)->fresh();
    $comments = array_column(array_slice(exportRows($export), 1), 15);
    expect($export->rows)->toBe($total)->and($comments)->toHaveCount($total)->and(array_unique($comments))->toHaveCount($total);

    $page = Livewire::test(ListStockMovements::class);
    $seen = [];

    foreach (range(1, (int) ceil($total / 25)) as $number) {
        $page->call('gotoPage', $number);
        array_push($seen, ...collect($page->instance()->getTableRecords()->items())->pluck('id')->all());
    }

    expect($seen)->toHaveCount($total)->and(array_unique($seen))->toHaveCount($total);
});

it('takes the shop’s own «Другое» as the reason that needs a comment, else none (SJ-11)', function (array $reasons, ?string $expected): void {
    $migration = require database_path('settings/2026_12_26_000950_add_adjustment_comment_reason.php');
    warehouse(['adjustment_reasons' => $reasons]);
    $migration->down();

    $migration->up();
    // The stored values: the settings cache of this process still holds the earlier ones.
    $stored = fn (string $name): mixed => json_decode((string) DB::table('settings')->where('group', 'warehouse')->where('name', $name)->value('payload'), true);

    expect($stored('adjustment_comment_reason'))->toBe($expected)
        ->and($stored('adjustment_reasons'))->toBe($reasons);
})->with([
    'other case' => [['Брак', 'ДРУГОЕ'], 'ДРУГОЕ'],
    'no such reason' => [['Брак', 'Иное'], null],
]);
