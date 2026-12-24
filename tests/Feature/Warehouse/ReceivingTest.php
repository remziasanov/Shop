<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\PriceChangeSource;
use App\Enums\PriceRuleAction;
use App\Enums\ReceivingCostMode;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Exceptions\ReceivingException;
use App\Exceptions\StaleDocumentException;
use App\Exceptions\StockOperationException;
use App\Filament\Resources\StockReceipts\Pages\CreateStockReceipt;
use App\Filament\Resources\StockReceipts\Pages\EditStockReceipt;
use App\Filament\Resources\StockReceipts\Pages\ListStockReceipts;
use App\Filament\Resources\StockReceipts\Pages\ViewStockReceipt;
use App\Filament\Resources\StockReceipts\RelationManagers\ReceiptItemsRelationManager;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use App\Models\AdminAuditEntry;
use App\Models\PriceHistory;
use App\Models\PriceRule;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\User;
use App\Services\Import\ImportReader;
use App\Services\Orders\OrderService;
use App\Services\Warehouse\ReceiptFileParser;
use App\Services\Warehouse\ReceivingService;
use App\Services\Warehouse\WarehousePdfRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ImportFiles;

beforeEach(function (): void {
    sales(['stock_tracking' => true]);
    warehouse(['receiving_enabled' => true]);
});

function rcClerk(): User
{
    return User::factory()->admin()->create(['name' => 'Кладовщик Тестов']);
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $header
 */
function rcDraft(User $user, array $lines, array $header = []): StockReceipt
{
    return app(ReceivingService::class)->create($header, $lines, $user)->fresh();
}

/** @return array{product_id: int, variant_id: int|null, qty: int, price: string|null} */
function rcLine(mixed $unit, int $qty, ?string $price = null): array
{
    return ['product_id' => $unit->stockProductId(), 'variant_id' => $unit->stockVariantId(), 'qty' => $qty, 'price' => $price];
}

function rcPost(StockReceipt $receipt, User $user): StockReceipt
{
    return app(ReceivingService::class)->post($receipt->id, $receipt->fresh()->version, $user);
}

function rcCancel(StockReceipt $receipt, User $user, string $reason = 'ошибка поставки'): array
{
    return app(ReceivingService::class)->cancel($receipt->id, $reason, $receipt->fresh()->version, $user);
}

// ------------------------------------------------------------------ RC-01

it('does not exist while the switch is off (RC-01)', function (): void {
    warehouse(['receiving_enabled' => false]);
    $this->actingAs(rcClerk());

    expect(StockReceiptResource::canAccess())->toBeFalse();
    $this->get(StockReceiptResource::getUrl('index'))->assertNotFound();
    $this->get(StockReceiptResource::getUrl('create'))->assertNotFound();

    warehouse(['receiving_enabled' => true]);
    $this->get(StockReceiptResource::getUrl('index'))->assertOk();
});

it('checks a right for every action, also on the server (RC-01, RC-13)', function (): void {
    $admin = rcClerk();
    $product = sellable(['stock_qty' => 1]);
    $draft = rcDraft($admin, [rcLine($product, 1)]);
    $viewer = staffWith(['stock_receipts.view']);

    $this->actingAs($viewer);
    $this->get(StockReceiptResource::getUrl('view', ['record' => $draft]))->assertOk();
    $this->get(StockReceiptResource::getUrl('create'))->assertForbidden();
    $this->get(StockReceiptResource::getUrl('edit', ['record' => $draft]))->assertForbidden();
    Livewire::test(ViewStockReceipt::class, ['record' => $draft->id])->assertActionHidden('post')->assertActionHidden('deleteReceipt')->assertActionHidden('copyReceipt');

    $service = app(ReceivingService::class);
    expect(fn () => $service->create([], [], $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->post($draft->id, $draft->version, $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->addLines($draft->id, [rcLine($product, 1)], $draft->version, $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->delete($draft->id, $draft->version, $viewer))->toThrow(AuthorizationException::class);

    // «Менеджер» prepares, the administrator posts.
    $preparer = staffWith(['stock_receipts.view', 'stock_receipts.create', 'stock_receipts.update']);
    expect(fn () => $service->post($draft->id, $draft->version, $preparer))->toThrow(AuthorizationException::class)
        ->and($product->fresh()->stock_qty)->toBe(1);

    $posted = rcPost($draft, $admin);
    expect(fn () => $service->cancel($posted->id, 'x', $posted->version, $preparer))->toThrow(AuthorizationException::class);
});

// ------------------------------------------------------------------ RC-02, RC-03, RC-09

it('numbers a draft and keeps totals; a draft changes no stock and no price (RC-02, RC-09)', function (): void {
    $user = rcClerk();
    $a = sellable(['stock_qty' => 3, 'cost_price' => '10.00']);
    $b = sellable(['stock_qty' => 4]);

    $draft = rcDraft($user, [rcLine($a, 2, '12.50'), rcLine($b, 3)], ['supplier' => '  ООО «Поставка»  ', 'update_costs' => true]);

    expect([$draft->number, $draft->status, $draft->supplier, $draft->items_count, $draft->units_count, $draft->total])
        ->toBe(['ПР-000001', StockDocumentStatus::Draft, 'ООО «Поставка»', 2, 5, '25.00'])
        ->and($a->fresh()->stock_qty)->toBe(3)->and($a->fresh()->cost_price)->toBe('10.00')
        ->and($draft->created_by_user_id)->toBe($user->id);
});

it('merges lines of one unit and warns when the prices differ (RC-03)', function (): void {
    $user = rcClerk();
    $product = sellable();
    $draft = rcDraft($user, [rcLine($product, 2, '10.00')]);

    $result = app(ReceivingService::class)->addLines($draft->id, [rcLine($product, 3, '11.00'), rcLine($product, 1)], $draft->version, $user);
    $item = $draft->items()->firstOrFail();

    expect($draft->items()->count())->toBe(1)->and([$item->qty, $item->price, $item->total])->toBe([6, '11.00', '66.00'])
        ->and($result['warnings'])->toHaveCount(1);
});

it('refuses a card with variants, a deleted product, bad quantities and prices (RC-03)', function (): void {
    $user = rcClerk();
    $color = optionWith('Цвет', ['Красный']);
    $card = variantCard([], $color);
    $variant = variantOf($card, [$color->values[0]]);
    $deleted = sellable();
    $deleted->delete();
    $product = sellable();
    $create = fn (array $line) => fn () => rcDraft($user, [$line]);

    expect($create(rcLine($card, 1)))->toThrow(ReceivingException::class)
        ->and($create(rcLine($deleted, 1)))->toThrow(ReceivingException::class)
        ->and($create(rcLine($product, 0)))->toThrow(ReceivingException::class)
        ->and($create(rcLine($product, ReceivingService::MAX_QTY + 1)))->toThrow(ReceivingException::class)
        ->and($create(rcLine($product, 1, '-1')))->toThrow(ReceivingException::class)
        ->and($create(['product_id' => $product->id, 'variant_id' => $variant->id, 'qty' => 1]))->toThrow(ReceivingException::class)
        ->and(rcDraft($user, [rcLine($variant, 1)])->items()->first()->variant_label)->toContain('Красный')
        ->and(StockReceipt::query()->count())->toBe(1);
});

it('keeps at most 500 lines in a document (RC-03)', function (): void {
    $user = rcClerk();
    $first = sellable();
    $draft = rcDraft($user, []);
    $lines = [];

    foreach (Product::factory()->count(ReceivingService::MAX_LINES)->inCategory($first->category)->create() as $product) {
        $lines[] = rcLine($product, 1);
    }

    app(ReceivingService::class)->addLines($draft->id, $lines, $draft->version, $user);

    expect($draft->fresh()->items_count)->toBe(ReceivingService::MAX_LINES)
        ->and(fn () => app(ReceivingService::class)->addLines($draft->id, [rcLine($first, 1)], $draft->fresh()->version, $user))->toThrow(ReceivingException::class)
        ->and($draft->items()->count())->toBe(ReceivingService::MAX_LINES);
});

it('refuses a save over another staff member’s change and names who (RC-09)', function (): void {
    $user = rcClerk();
    $other = User::factory()->admin()->create(['name' => 'Пётр Смирнов']);
    $draft = rcDraft($user, []);
    app(ReceivingService::class)->saveHeader($draft->id, ['supplier' => 'А'], $draft->version, $other);

    expect(fn () => app(ReceivingService::class)->saveHeader($draft->id, ['supplier' => 'Б'], $draft->version, $user))
        ->toThrow(StaleDocumentException::class, 'Пётр Смирнов')
        ->and($draft->fresh()->supplier)->toBe('А');
});

it('deletes only a draft (RC-09, RC-12)', function (): void {
    $user = rcClerk();
    $product = sellable();
    $posted = rcPost(rcDraft($user, [rcLine($product, 1)]), $user);
    $draft = rcDraft($user, [rcLine($product, 1)]);

    expect(fn () => app(ReceivingService::class)->delete($posted->id, $posted->version, $user))->toThrow(AuthorizationException::class);
    app(ReceivingService::class)->delete($draft->id, $draft->version, $user);

    expect(StockReceipt::query()->pluck('id')->all())->toBe([$posted->id])
        ->and(AdminAuditEntry::query()->where('action', AuditAction::StockReceiptDeleted->value)->count())->toBe(1);
});

// ------------------------------------------------------------------ RC-06

it('posts in one go: stock of products and variants, journal rows of the document, audit (RC-06, RC-12)', function (): void {
    $user = rcClerk();
    $color = optionWith('Цвет', ['Красный', 'Синий']);
    $card = variantCard([], $color);
    $red = variantOf($card, [$color->values[0]], ['stock_qty' => 2]);
    $product = sellable(['stock_qty' => 5]);
    $draft = rcDraft($user, [rcLine($red, 4, '7.00'), rcLine($product, 3, '2.00')], ['supplier' => 'ООО Секрет']);

    $posted = rcPost($draft, $user);

    expect($posted->status)->toBe(StockDocumentStatus::Posted)->and($posted->posted_by_user_id)->toBe($user->id)
        ->and($red->fresh()->stock_qty)->toBe(6)->and($card->fresh()->stock_qty)->toBe(6)->and($product->fresh()->stock_qty)->toBe(8)
        ->and($posted->items->pluck('applied_qty')->all())->toBe([4, 3]);
    $row = movements($card, $red)->last();
    expect([$row->reason, $row->source_type, $row->source_id, $row->source_number, $row->variant_label, $row->stock_delta])
        ->toBe([StockMovementReason::Receiving, StockDocumentType::Receipt, $posted->id, $posted->number, 'Цвет: Красный', 4]);
    $entry = AdminAuditEntry::query()->where('action', AuditAction::StockReceiptPosted->value)->firstOrFail();
    expect($entry->data['number'])->toBe($posted->number)->and($entry->data['units'])->toBe(7)
        ->and(json_encode($entry->data))->not->toContain('Секрет');
    assertJournalContinuous($product);
});

it('leaves an untracked unit alone unless tracking starts with the receipt (RC-06)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => null]);

    $first = rcPost(rcDraft($user, [rcLine($product, 3)]), $user);
    expect($product->fresh()->stock_qty)->toBeNull()->and($first->items->first()->applied_qty)->toBe(0);

    $second = rcPost(rcDraft($user, [rcLine($product, 3)], ['start_tracking' => true]), $user);
    expect($product->fresh()->stock_qty)->toBe(3)->and($second->items->first()->applied_qty)->toBe(3);
});

it('cannot be posted twice or with an old version (RC-06)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => 1]);
    $draft = rcDraft($user, [rcLine($product, 2)]);
    $service = app(ReceivingService::class);

    expect(fn () => $service->post($draft->id, $draft->version - 1, $user))->toThrow(StaleDocumentException::class);
    $posted = rcPost($draft, $user);
    expect(fn () => $service->post($posted->id, $posted->version, $user))->toThrow(ReceivingException::class)
        ->and(fn () => $service->post(rcDraft($user, [])->id, 1, $user))->toThrow(ReceivingException::class)
        ->and($product->fresh()->stock_qty)->toBe(3);
});

// ------------------------------------------------------------------ RC-07

it('sets the last price only with the checkbox; a variant gets its own (RC-07)', function (): void {
    $user = rcClerk();
    $color = optionWith('Цвет', ['Красный']);
    $card = variantCard(['cost_price' => '50.00'], $color);
    $red = variantOf($card, [$color->values[0]], ['stock_qty' => 1]);
    $product = sellable(['stock_qty' => 1, 'cost_price' => '100.00']);

    rcPost(rcDraft($user, [rcLine($product, 1, '120.00')]), $user);
    expect($product->fresh()->cost_price)->toBe('100.00');

    $posted = rcPost(rcDraft($user, [rcLine($product, 1, '120.00'), rcLine($red, 1, '70.00')], ['update_costs' => true]), $user);

    expect($product->fresh()->cost_price)->toBe('120.00')->and($red->fresh()->cost_price)->toBe('70.00')->and($card->fresh()->cost_price)->toBe('50.00')
        ->and($posted->items->pluck('prev_cost_price')->all())->toBe(['100.00', null])
        ->and(PriceHistory::query()->where('source', PriceChangeSource::Receiving->value)->where('field', 'cost_price')->count())->toBe(2)
        ->and(PriceHistory::query()->where('source', PriceChangeSource::Receiving->value)->first()->user_id)->toBe($user->id);
});

it('counts a weighted average in kopecks, half up (RC-07)', function (?string $previous, ?int $stock, int $qty, string $price, string $expected): void {
    warehouse(['receiving_cost_mode' => ReceivingCostMode::Average]);
    $user = rcClerk();
    $product = sellable(['stock_qty' => $stock, 'cost_price' => $previous]);

    rcPost(rcDraft($user, [rcLine($product, $qty, $price)], ['update_costs' => true]), $user);

    expect($product->fresh()->cost_price)->toBe($expected);
})->with([
    'plain' => ['100.00', 3, 1, '200.00', '125.00'],
    'half a kopeck goes up' => ['0.01', 1, 1, '0.02', '0.02'],
    'below half goes down' => ['1.00', 2, 1, '1.01', '1.00'],
    'no previous price' => [null, 3, 1, '5.00', '5.00'],
    'nothing in stock' => ['100.00', 0, 2, '5.00', '5.00'],
    'untracked' => ['100.00', null, 2, '5.00', '5.00'],
]);

it('reprices the storefront by a rule from the purchase price (RC-07)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => 1, 'cost_price' => '100.00']);
    PriceRule::factory()->create(['action' => PriceRuleAction::CostMarkupPercent, 'value' => '50', 'is_active' => true]);
    $draft = rcDraft($user, [rcLine($product, 1, '400.00')], ['update_costs' => true]);

    $preview = app(ReceivingService::class)->preview($draft);
    expect([$preview['cost_changes'], $preview['repriced']])->toBe([1, 1])
        ->and($preview['lines'][0]['cost'])->toBe(10000)->and($preview['lines'][0]['new_cost'])->toBe(40000);

    rcPost($draft, $user);
    expect($product->fresh()->final_price)->toBe('600.00');
});

// ------------------------------------------------------------------ RC-05

it('previews the figures and warns about what will not happen (RC-05)', function (): void {
    $user = rcClerk();
    $tracked = sellable(['stock_qty' => 2, 'cost_price' => '10.00']);
    $untracked = sellable(['stock_qty' => null, 'is_active' => false]);
    $draft = rcDraft($user, [rcLine($tracked, 3, '100.00'), rcLine($untracked, 1)], ['update_costs' => true]);

    $lines = app(ReceivingService::class)->preview($draft)['lines'];

    expect([$lines[0]['stock'], $lines[0]['qty'], $lines[0]['after']])->toBe([2, 3, 5])
        ->and(implode(' ', $lines[0]['warnings']))->toContain('50 %')
        ->and($lines[1]['after'])->toBeNull()
        ->and(implode(' ', $lines[1]['warnings']))->toContain('не ведётся', 'выключен', 'Нет цены');
});

// ------------------------------------------------------------------ RC-08

it('cancels: the stock and the price return, the copy is a new draft (RC-08)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => 5, 'cost_price' => '100.00']);
    $posted = rcPost(rcDraft($user, [rcLine($product, 3, '150.00')], ['update_costs' => true, 'supplier' => 'А']), $user);

    $kept = rcCancel($posted, $user);

    expect($kept)->toBe([])->and($product->fresh()->stock_qty)->toBe(5)->and($product->fresh()->cost_price)->toBe('100.00')
        ->and($posted->fresh()->status)->toBe(StockDocumentStatus::Cancelled)->and($posted->fresh()->cancel_reason)->toBe('ошибка поставки')
        ->and(movements($product)->last()->reason)->toBe(StockMovementReason::ReceivingCancelled)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::StockReceiptCancelled->value)->count())->toBe(1)
        ->and(fn () => rcPost($posted, $user))->toThrow(ReceivingException::class);

    $copy = app(ReceivingService::class)->copy($posted->fresh(), $user)['receipt'];
    expect($copy->status)->toBe(StockDocumentStatus::Draft)->and($copy->number)->not->toBe($posted->number)
        ->and($copy->items()->first()->qty)->toBe(3)->and($copy->supplier)->toBe('А');
});

it('refuses to cancel as a whole when the goods are sold or reserved (RC-08)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => 0, 'cost_price' => '10.00']);
    $other = sellable(['stock_qty' => 0]);
    $posted = rcPost(rcDraft($user, [rcLine($product, 3, '20.00'), rcLine($other, 2)], ['update_costs' => true]), $user);
    app(OrderService::class)->createFromCart(cartWith($product), checkoutData());

    expect(fn () => rcCancel($posted, $user))->toThrow(StockOperationException::class)
        ->and($product->fresh()->stock_qty)->toBe(2)->and($other->fresh()->stock_qty)->toBe(2)
        ->and($product->fresh()->cost_price)->toBe('20.00')
        ->and($posted->fresh()->status)->toBe(StockDocumentStatus::Posted);
});

it('keeps a purchase price that was changed after the receipt and lists it (RC-08)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => 0, 'cost_price' => '10.00']);
    $posted = rcPost(rcDraft($user, [rcLine($product, 3, '20.00')], ['update_costs' => true]), $user);
    $product->fresh()->update(['cost_price' => '33.00']);

    $kept = rcCancel($posted, $user);

    expect($kept)->toHaveCount(1)->and($kept[0])->toContain($product->sku)
        ->and($product->fresh()->cost_price)->toBe('33.00')->and($product->fresh()->stock_qty)->toBe(0);
});

// ------------------------------------------------------------------ RC-04

it('reads a supplier file and names every error (RC-04)', function (): void {
    $color = optionWith('Цвет', ['Красный']);
    $card = variantCard(['sku' => 'CARD-1'], $color);
    variantOf($card, [$color->values[0]], ['sku' => 'VAR-1', 'barcode' => '4600000000017']);
    sellable(['sku' => 'P-1']);
    $gone = sellable(['sku' => 'GONE-1']);
    $gone->delete();

    $rows = app(ReceiptFileParser::class)->parse(ImportFiles::csv([
        ['артикул', 'КОЛИЧЕСТВО', 'Цена закупки'],
        ['P-1', '2', '1 290,50'],
        ['4600000000017', '1', ''],
        ['VAR-1', '1.0', '5'],
        ['CARD-1', '1', ''],
        ['НЕТ-1', '1', ''],
        ['GONE-1', '1', ''],
        ['P-1', '1,5', 'abc'],
        ['=1+1', '0', ''],
    ], ';', 'Windows-1251'));

    expect(array_column($rows, 'error'))->sequence(
        fn ($e) => $e->toBeNull(),
        fn ($e) => $e->toBeNull(),
        fn ($e) => $e->toBeNull(),
        fn ($e) => $e->toContain('карточки с модификациями'),
        fn ($e) => $e->toContain('не найден'),
        fn ($e) => $e->toContain('удалён'),
        fn ($e) => $e->toContain('целое', 'не число'),
        fn ($e) => $e->toContain('не найден', 'целое'),
    )->and($rows[0]['price'])->toBe('1290.50')->and($rows[1]['variant_id'])->not->toBeNull();
});

it('adds the good rows of a file through the table and offers the errors (RC-04)', function (): void {
    $user = rcClerk();
    $this->actingAs($user);
    $product = sellable(['sku' => 'P-1']);
    $draft = rcDraft($user, []);
    $file = UploadedFile::fake()->createWithContent('supply.csv', "Артикул;Количество;Цена закупки\nP-1;2;10\nP-1;3;12\n=cmd;1;1\n");

    $table = Livewire::test(ReceiptItemsRelationManager::class, ['ownerRecord' => $draft, 'pageClass' => EditStockReceipt::class]);
    $table->callTableAction('fromFile', data: ['file' => $file]);
    expect($table->get('fileRows'))->toHaveCount(3)->and($draft->items()->count())->toBe(0);
    $table->callMountedTableAction();

    expect($draft->items()->count())->toBe(1)->and($draft->items()->first()->qty)->toBe(5)->and($draft->items()->first()->price)->toBe('12.00')
        ->and($draft->fresh()->units_count)->toBe(5);
});

it('escapes formulas in the file of errors and gives a template (RC-04, NF-111)', function (): void {
    $parser = app(ReceiptFileParser::class);
    $rows = $parser->parse(ImportFiles::csv([['Артикул', 'Количество'], ['=cmd|x', '1'], ['@sum', '1']]));
    $path = ImportFiles::tempPath('xlsx');
    $parser->errors($rows, $path);
    $template = ImportFiles::tempPath('xlsx');
    $parser->template($template);
    $reader = new ImportReader;

    expect(array_column(array_values(iterator_to_array($reader->open($path))), 0))->toBe(['Артикул', "'=cmd|x", "'@sum"])
        ->and($reader->headers($template))->toBe(['Артикул', 'Количество', 'Цена закупки']);
});

it('refuses too many rows, missing columns and a big file (RC-04)', function (): void {
    $parser = app(ReceiptFileParser::class);
    $rows = [['Артикул', 'Количество'], ...array_fill(0, ReceivingService::MAX_LINES + 1, ['X', '1'])];
    $big = ImportFiles::tempPath('csv');
    file_put_contents($big, str_repeat('a', ReceiptFileParser::MAX_BYTES + 1));

    expect(fn () => $parser->parse(ImportFiles::csv($rows)))->toThrow(ReceivingException::class, '500')
        ->and(fn () => $parser->parse(ImportFiles::csv([['Название'], ['x']])))->toThrow(ReceivingException::class, 'Артикул')
        ->and(fn () => $parser->parse($big))->toThrow(ReceivingException::class, '2 МБ');
});

// ------------------------------------------------------------------ RC-10, RC-11, pages

it('lists, searches and shows a document (RC-10)', function (): void {
    $user = rcClerk();
    $this->actingAs($user);
    $product = sellable(['sku' => 'FIND-ME']);
    $one = rcDraft($user, [rcLine($product, 1)], ['supplier' => 'Альфа', 'supplier_doc_number' => 'УПД-77']);
    $two = rcDraft($user, [], ['supplier' => 'Бета']);
    $posted = rcPost($one, $user);

    Livewire::test(ListStockReceipts::class)
        ->assertCanSeeTableRecords([$posted, $two])
        ->searchTable('FIND')->assertCanSeeTableRecords([$posted])->assertCanNotSeeTableRecords([$two])
        ->searchTable('УПД-77')->assertCanSeeTableRecords([$posted])->assertCanNotSeeTableRecords([$two])
        ->searchTable('Бета')->assertCanSeeTableRecords([$two])
        ->searchTable('')->filterTable('status', 'draft')->assertCanSeeTableRecords([$two])->assertCanNotSeeTableRecords([$posted]);

    $this->get(StockReceiptResource::getUrl('view', ['record' => $posted]))->assertOk()->assertSee($posted->number)->assertDontSee('Движение по документу');
    warehouse(['journal_enabled' => true]);
    Livewire::test(ViewStockReceipt::class, ['record' => $posted->id])->assertActionVisible('movements')->assertActionVisible('cancelReceipt')->assertActionHidden('post');
    $this->get(StockReceiptResource::getUrl('edit', ['record' => $posted]))->assertForbidden();
});

it('creates and posts through the pages (RC-05, RC-06)', function (): void {
    $user = rcClerk();
    $this->actingAs($user);
    $product = sellable(['stock_qty' => 1]);

    Livewire::test(CreateStockReceipt::class)->fillForm(['supplier' => 'Альфа'])->call('create')->assertHasNoFormErrors();
    $draft = StockReceipt::query()->firstOrFail();
    Livewire::test(ReceiptItemsRelationManager::class, ['ownerRecord' => $draft, 'pageClass' => EditStockReceipt::class])
        ->callTableAction('addLine', data: ['unit' => 'p:'.$product->id, 'qty' => 4, 'price' => '3']);

    Livewire::test(EditStockReceipt::class, ['record' => $draft->id])
        ->fillForm(['supplier' => 'Альфа плюс'])
        ->mountAction('post')->assertMountedActionModalSee($product->sku)->callMountedAction();

    expect($draft->fresh()->status)->toBe(StockDocumentStatus::Posted)->and($draft->fresh()->supplier)->toBe('Альфа плюс')
        ->and($product->fresh()->stock_qty)->toBe(5);
});

it('shows a document of 500 lines with at most 12 queries (NF-109)', function (): void {
    $user = rcClerk();
    $this->actingAs($user);
    $product = sellable();
    $draft = rcDraft($user, []);
    $lines = Product::factory()->count(60)->inCategory($product->category)->create()->map(fn ($p) => rcLine($p, 1))->all();
    app(ReceivingService::class)->addLines($draft->id, $lines, $draft->version, $user);
    $this->get(StockReceiptResource::getUrl('view', ['record' => $draft]));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get(StockReceiptResource::getUrl('view', ['record' => $draft]))->assertOk();
    $view = count(DB::getQueryLog());
    DB::flushQueryLog();
    Livewire::test(ReceiptItemsRelationManager::class, ['ownerRecord' => $draft->fresh(), 'pageClass' => ViewStockReceipt::class])->assertOk();
    $table = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($view + $table)->toBeLessThanOrEqual(12);
});

it('prints the receipt note with its number and total (RC-11)', function (): void {
    $user = rcClerk();
    $product = sellable();
    $draft = rcDraft($user, [rcLine($product, 2, '10.50'), rcLine(sellable(), 1)], ['supplier' => 'ООО <Альфа>', 'supplier_doc_number' => 'УПД-5']);

    $text = pdfText(app(WarehousePdfRenderer::class)->receipt($draft));

    expect($text)->toContain('Приходная накладная', $draft->number, '<Альфа>', 'УПД-5', '21 ₽', 'Двадцать один', 'Сдал', 'Принял');
});

it('limits the PDF to ten a minute per staff member (NF-111)', function (): void {
    $user = rcClerk();
    $this->actingAs($user);
    $draft = rcDraft($user, [rcLine(sellable(), 1)]);
    $page = Livewire::test(ViewStockReceipt::class, ['record' => $draft->id]);

    foreach (range(1, 10) as $i) {
        $page->callAction('pdf')->assertFileDownloaded();
    }

    $page->callAction('pdf')->assertNotified(__('receiving.errors.rate_limit'));
});

// ------------------------------------------------------------------ review of PR #89

it('copies without the lines that cannot be added any more and names them (RC-08)', function (): void {
    $user = rcClerk();
    $color = optionWith('Цвет', ['Красный', 'Синий']);
    $card = variantCard([], $color);
    $red = variantOf($card, [$color->values[0]], ['sku' => 'RED-1']);
    $blue = variantOf($card, [$color->values[1]], ['sku' => 'BLUE-1']);
    $gone = sellable(['sku' => 'GONE-1']);
    $became = sellable(['sku' => 'BECAME-1']);
    $kept = sellable(['sku' => 'KEPT-1']);
    $source = rcDraft($user, [rcLine($red, 1), rcLine($blue, 1), rcLine($gone, 1), rcLine($became, 1), rcLine($kept, 1)]);
    $red->delete();
    $gone->delete();
    $became->forceFill(['has_variants' => true])->saveQuietly();

    ['receipt' => $copy, 'skipped' => $skipped] = app(ReceivingService::class)->copy($source->fresh(), $user);

    expect($copy->items()->pluck('sku')->all())->toBe(['BLUE-1', 'KEPT-1'])
        ->and($skipped)->toHaveCount(3)->and(implode(' ', $skipped))->toContain('RED-1', 'GONE-1', 'BECAME-1');
});

it('treats a price of 0 as no price: the purchase price stays and the preview says so (RC-07)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => 2, 'cost_price' => '100.00']);
    $draft = rcDraft($user, [rcLine($product, 1, '0')], ['update_costs' => true]);

    $line = app(ReceivingService::class)->preview($draft)['lines'][0];
    expect($line['new_cost'])->toBeNull()->and(implode(' ', $line['warnings']))->toContain('Нет цены');

    rcPost($draft, $user);
    expect($product->fresh()->cost_price)->toBe('100.00')->and($product->fresh()->stock_qty)->toBe(3);
});

it('averages from the card cost for a variant that inherits it (RC-07)', function (): void {
    warehouse(['receiving_cost_mode' => ReceivingCostMode::Average]);
    $user = rcClerk();
    $color = optionWith('Цвет', ['Красный']);
    $card = variantCard(['cost_price' => '100.00'], $color);
    $red = variantOf($card, [$color->values[0]], ['stock_qty' => 3]);

    $posted = rcPost(rcDraft($user, [rcLine($red, 1, '200.00')], ['update_costs' => true]), $user);

    expect($red->fresh()->cost_price)->toBe('125.00')->and($card->fresh()->cost_price)->toBe('100.00')
        ->and($posted->items->first()->prev_cost_price)->toBeNull();
    rcCancel($posted, $user);
    expect($red->fresh()->cost_price)->toBeNull();
});

it('takes the new price when the stock is zero or below (RC-07)', function (): void {
    warehouse(['receiving_cost_mode' => ReceivingCostMode::Average]);
    $service = app(ReceivingService::class);

    expect($service->newCost(10000, -3, 5, 700))->toBe(700)->and($service->newCost(10000, 0, 5, 700))->toBe(700);
});

it('refuses every action once receiving is switched off, also on an open page (RC-01)', function (): void {
    $user = rcClerk();
    $product = sellable(['stock_qty' => 1]);
    $draft = rcDraft($user, [rcLine($product, 1)]);
    warehouse(['receiving_enabled' => false]);

    expect(fn () => rcPost($draft, $user))->toThrow(AuthorizationException::class)
        ->and(fn () => rcDraft($user, []))->toThrow(AuthorizationException::class)
        ->and($user->can('view', $draft))->toBeFalse()
        ->and($product->fresh()->stock_qty)->toBe(1);
});

it('reads the version from the database, not from the browser event (RC-09)', function (): void {
    $user = rcClerk();
    $this->actingAs($user);
    $draft = rcDraft($user, []);
    app(ReceivingService::class)->saveHeader($draft->id, ['supplier' => 'А'], $draft->version, $user);

    Livewire::test(EditStockReceipt::class, ['record' => $draft->id])
        ->dispatch('receipt-changed', version: 999)
        ->assertSet('version', $draft->fresh()->version);
    Livewire::test(ReceiptItemsRelationManager::class, ['ownerRecord' => $draft->fresh(), 'pageClass' => EditStockReceipt::class])
        ->dispatch('receipt-changed', version: 999)
        ->assertSet('version', $draft->fresh()->version);
});

it('prints 500 lines within the memory of the hosting (RC-11)', function (): void {
    $user = rcClerk();
    $category = sellable()->category;
    $lines = Product::factory()->count(ReceivingService::MAX_LINES)->inCategory($category)
        ->create(['name' => 'Длинное название товара для проверки переноса строк в накладной'])
        ->map(fn ($product) => rcLine($product, 100, '99999.99'))->all();
    $draft = rcDraft($user, $lines);
    $renderer = app(WarehousePdfRenderer::class);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage(true);

    $pdf = $renderer->receipt($draft);

    // About 70 MB are taken by the application in a request: 40 MB more leaves a margin under 128 MB.
    expect(memory_get_peak_usage(true) - $before)->toBeLessThan(40 * 1024 * 1024);
    $text = pdfText($pdf);
    expect($text)->toContain($draft->number, ' 500 ', $draft->items()->get()->last()->sku)
        // The head of the table is repeated on every page.
        ->and(substr_count($text, 'Артикул'))->toBeGreaterThan(5);
});
