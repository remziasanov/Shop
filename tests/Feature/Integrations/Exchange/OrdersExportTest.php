<?php

declare(strict_types=1);

use App\Enums\ExchangeDirection;
use App\Enums\ExchangeOrdersBundles;
use App\Enums\ExchangeOrdersDocumentTotal;
use App\Enums\ExchangeOrdersFormat;
use App\Enums\ExchangeOrdersSchedule;
use App\Enums\ExchangeRunState;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\OrderStatus;
use App\Filament\Resources\Exchange\ExchangeRuns\Pages\ListExchangeRuns;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\ListExchangeSources;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Models\ExchangeRun;
use App\Models\Export;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Integrations\Exchange\ExchangeOrdersAmounts;
use App\Services\Integrations\Exchange\ExchangeOrdersExports;
use App\Services\Integrations\Exchange\ExchangePaths;
use App\Settings\IntegrationSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(fn () => $this->travelTo('2027-03-01 12:00:00'));
afterEach(fn () => cleanExchangeFolders());

/** A request with one line, as the staff sees it. */
function exportedOrder(string $status = 'confirmed', array $attributes = [], int $qty = 2, string $price = '100.00'): Order
{
    $sum = Money::toRubles(Money::fromRubles($price) * $qty);
    $order = Order::factory()->create(array_merge(['status' => $status, 'items_total' => $sum, 'total' => $sum], $attributes));
    OrderItem::factory()->create(['order_id' => $order->id, 'sku' => 'SKU-'.$order->id, 'price' => $price, 'qty' => $qty, 'total' => $sum]);

    return $order;
}

/** «Выгрузить сейчас» two minutes later (the window ends a minute ago); the queue runs inline. */
function exportNow(?User $actor = null): ?Export
{
    test()->travel(2)->minutes();
    $export = app(ExchangeOrdersExports::class)->request($actor ?? User::factory()->admin()->create());

    return $export?->refresh();
}

/** @return list<string> */
function exportedNumbers(Export $export): array
{
    $body = (string) Storage::disk(ExportManager::DISK)->get((string) $export->file_path);

    if ($export->type === ExportType::OrdersCommerceMl) {
        return array_column(commerceMlDocuments($body), 'number');
    }

    return array_values(array_unique(array_column(array_slice(xlsxRows(Storage::disk(ExportManager::DISK)->path((string) $export->file_path)), 1), 0)));
}

function cursor(): mixed
{
    $settings = app(IntegrationSettings::class);
    $settings->refresh();

    return $settings->exchange_orders_cursor;
}

it('does nothing while the order export is off (IX-01, IX-09)', function (array $values): void {
    ordersOn(array_merge(['exchange_orders_schedule' => ExchangeOrdersSchedule::Hourly], $values));
    exportedOrder();
    Queue::fake();

    $this->travel(2)->minutes();
    $this->artisan('shop:integrations')->assertSuccessful();

    Queue::assertNothingPushed();
    expect(ExchangeRun::query()->count())->toBe(0)->and(Export::query()->count())->toBe(0);
    expect(fn () => app(ExchangeOrdersExports::class)->request(User::factory()->admin()->create()))->toThrow(ValidationException::class);
})->with([
    'the exchange' => [['exchange_enabled' => false]],
    'the export' => [['exchange_orders_enabled' => false]],
]);

it('exports the confirmed requests, then only what changed, cancellations and deletions included (IX-08, IX-10)', function (): void {
    ordersOn(['exchange_orders_format' => ExchangeOrdersFormat::CommerceMl]);
    $confirmed = exportedOrder();
    $second = exportedOrder('completed');
    $new = exportedOrder('new');

    // Within the last minute: the next time.
    $this->travel(30)->seconds();
    $recent = exportedOrder();
    $this->travel(-30)->seconds();

    $export = exportNow();
    expect($export->type)->toBe(ExportType::OrdersCommerceMl)
        ->and($export->status)->toBe(ExportStatus::Completed)
        ->and($export->rows)->toBe(3)
        ->and(exportedNumbers($export))->toBe([$confirmed->number, $second->number, $recent->number])
        ->and($confirmed->fresh()->exchange_exported_at)->not->toBeNull()
        ->and($new->fresh()->exchange_exported_at)->toBeNull()
        // The mark is technical: the request did not change.
        ->and($confirmed->fresh()->updated_at->toDateTimeString())->toBe('2027-03-01 12:00:00');

    $run = ExchangeRun::query()->sole();
    expect($run->direction)->toBe(ExchangeDirection::Out)->and($run->exchange_source_id)->toBeNull()->and($run->export_id)->toBe($export->id)
        ->and($run->state)->toBe(ExchangeRunState::Done)->and($run->rows)->toBe(3)->and($run->bytes)->toBeGreaterThan(0)
        ->and($run->message_key)->toBe('integrations.exchange.orders.run.button');

    // Nothing changed: no file.
    expect(exportNow())->toBeNull()
        ->and(ExchangeRun::query()->latest('id')->first()->state)->toBe(ExchangeRunState::Unchanged);

    // Cancelled and deleted requests that went out before go out again; a confirmed «new» one does too.
    $confirmed->update(['status' => OrderStatus::Cancelled]);
    $second->delete();
    $new->update(['status' => OrderStatus::Confirmed]);
    $never = exportedOrder('new');
    $never->delete();

    $documents = commerceMlDocuments((string) Storage::disk(ExportManager::DISK)->get((string) exportNow()->file_path));
    $byNumber = array_column($documents, null, 'number');

    expect(array_keys($byNumber))->toEqualCanonicalizing([$confirmed->number, $second->number, $new->number])
        ->and($byNumber[$confirmed->number]['requisites']['Отменён'])->toBe('true')
        ->and($byNumber[$second->number]['requisites']['ПометкаУдаления'])->toBe('true')
        ->and($byNumber[$second->number]['lines'])->toBe([])
        ->and($byNumber[$second->number]['total'])->toBe('0.00');
});

it('gives the Excel table with the chosen kinds and statuses, «Удалён» rows and text money (IX-08)', function (): void {
    ordersOn();
    $order = exportedOrder();
    $reservation = Order::factory()->reservation()->create(['status' => 'reserved']);
    $new = exportedOrder('new');

    $export = exportNow();
    $rows = xlsxRows(Storage::disk(ExportManager::DISK)->path((string) $export->file_path));

    expect($export->type)->toBe(ExportType::Orders)
        ->and(exportedNumbers($export))->toBe([$order->number])
        ->and($rows[1])->toContain('200.00', '100.00')->not->toContain($new->number, $reservation->number);

    $order->delete();
    $rows = xlsxRows(Storage::disk(ExportManager::DISK)->path((string) exportNow()->file_path));
    expect($rows)->toHaveCount(2)->and($rows[1][0])->toBe($order->number)->and($rows[1][2])->toBe('Удалён');
});

it('keeps the document equal to the request to the kopeck: discounts, points, certificate, bundle, delivery (IX-08)', function (ExchangeOrdersBundles $mode): void {
    ordersOn(['exchange_orders_format' => ExchangeOrdersFormat::CommerceMl, 'exchange_orders_bundles' => $mode]);
    $certificate = GiftCertificate::factory()->create();
    $order = Order::factory()->create([
        'status' => 'confirmed', 'items_total' => '2000.02', 'delivery_price' => '299.99',
        'promo_code' => 'SALE', 'promo_discount' => '100.01', 'auto_discount' => '50.00', 'manual_discount' => '33.33', 'points_discount' => '17.00',
        // 2000.02 + 299.99 - 100.01 - 50.00 - 33.33 - 17.00
        'total' => '2099.67',
    ]);
    $order->forceFill(['certificate_amount' => '777.77', 'gift_certificate_id' => $certificate->id])->save();
    OrderItem::factory()->create(['order_id' => $order->id, 'sku' => 'CUP', 'price' => '333.34', 'qty' => 3, 'total' => '1000.02', 'promo_discount' => '100.01', 'auto_discount' => '50.00']);
    $bundle = OrderItem::factory()->create(['order_id' => $order->id, 'sku' => 'SET', 'price' => '1000.00', 'qty' => 1, 'total' => '1000.00']);
    $bundle->forceFill(['is_bundle' => true, 'points_discount' => '17.00'])->save();

    foreach ([['PART-A', 3, '333.33'], ['PART-B', 1, '666.67']] as $i => [$sku, $qty, $amount]) {
        (new OrderItemComponent)->forceFill([
            'order_item_id' => $bundle->id, 'sku' => $sku, 'name' => $sku, 'unit' => 'шт', 'unit_qty' => $qty, 'qty' => $qty, 'amount' => $amount, 'position' => $i,
        ])->save();
    }

    $document = commerceMlDocuments((string) Storage::disk(ExportManager::DISK)->get((string) exportNow()->file_path))[0];
    $sum = array_sum(array_map(fn (array $line): int => Money::fromRubles($line['total']), $document['lines']));

    expect($document['total'])->toBe('1321.90')
        ->and($sum)->toBe(132190)
        ->and($document['requisites']['Оплачено сертификатом'])->toBe('777.77')
        ->and(array_column($document['lines'], 'sku'))->toBe($mode === ExchangeOrdersBundles::Parts ? ['CUP', 'PART-A', 'PART-B', ''] : ['CUP', 'SET', '']);
})->with([ExchangeOrdersBundles::Bundle, ExchangeOrdersBundles::Parts]);

it('gives the full total and keeps the certificate off the rows when the setting says so (IX-08)', function (): void {
    ordersOn(['exchange_orders_format' => ExchangeOrdersFormat::CommerceMl, 'exchange_orders_document_total' => ExchangeOrdersDocumentTotal::Full]);
    $order = exportedOrder(qty: 3, price: '333.33');
    $order->forceFill(['certificate_amount' => '777.77', 'gift_certificate_id' => GiftCertificate::factory()->create()->id])->save();

    $body = (string) Storage::disk(ExportManager::DISK)->get((string) exportNow()->file_path);
    $document = commerceMlDocuments($body)[0];

    expect($document['total'])->toBe('999.99')
        ->and(array_sum(array_map(fn (array $line): int => Money::fromRubles($line['total']), $document['lines'])))->toBe(99999)
        ->and($document['requisites']['Оплачено сертификатом'])->toBe('777.77')
        ->and($body)->not->toContain('<Скидка>');
});

it('splits an amount by largest remainder (IX-08)', function (): void {
    $amounts = new ExchangeOrdersAmounts;

    expect($amounts->split(2, [1, 1, 1]))->toBe([1, 1, 0])
        ->and($amounts->split(100, [3, 3, 3]))->toBe([34, 33, 33])
        ->and($amounts->split(7, [0, 0]))->toBe([7, 0])
        ->and(array_sum($amounts->split(999999999, [123456789, 987654321, 5])))->toBe(999999999);
});

it('gives a bundle as its components in Excel too (IX-08)', function (): void {
    ordersOn(['exchange_orders_bundles' => ExchangeOrdersBundles::Parts]);
    $order = exportedOrder(qty: 1, price: '1000.00');
    $item = $order->items()->sole();
    $item->forceFill(['is_bundle' => true])->save();

    foreach ([['PART-A', 2, '600.00'], ['PART-B', 1, '400.00']] as $i => [$sku, $qty, $amount]) {
        (new OrderItemComponent)->forceFill(['order_item_id' => $item->id, 'sku' => $sku, 'name' => $sku, 'unit' => 'шт', 'unit_qty' => $qty, 'qty' => $qty, 'amount' => $amount, 'position' => $i])->save();
    }

    $rows = xlsxRows(Storage::disk(ExportManager::DISK)->path((string) exportNow()->file_path));
    $header = $rows[0];
    $column = fn (array $row, string $key): string => $row[array_search(__('admin_orders.export.columns.'.$key), $header, true)];

    expect($rows)->toHaveCount(3)
        ->and([$column($rows[1], 'sku'), $column($rows[1], 'price'), $column($rows[1], 'qty'), $column($rows[1], 'line_total')])->toBe(['PART-A', '300.00', '2', '600.00'])
        ->and($column($rows[2], 'line_total'))->toBe('400.00');
});

it('puts no data of the buyer in the file unless both the switch and the policy flag say so (IX-08, NF-178)', function (ExchangeOrdersFormat $format, bool $switch, bool $ack, bool $shown): void {
    ordersOn(['exchange_orders_format' => $format, 'exchange_orders_contacts' => $switch, 'integrations_policy_ack' => $ack]);
    $order = exportedOrder(attributes: [
        'customer_name' => '=Ирина Уникальная', 'customer_phone' => '+79990002233', 'customer_email' => 'unique@example.test',
        'delivery_address' => 'улица Тестовая, 7', 'customer_comment' => 'Позвоните заранее',
    ]);
    $order->forceFill(['tracking_number' => 'TRACK-1', 'manual_source' => 'Звонок Ирины', 'payer_snapshot' => ['company' => ['name' => 'ООО Уникум', 'inn' => '7700000000', 'legal_address' => 'город Тестовый']]])->save();

    $export = exportNow();
    $disk = Storage::disk(ExportManager::DISK);
    $content = $format === ExchangeOrdersFormat::CommerceMl
        ? (string) $disk->get((string) $export->file_path)
        : implode("\n", array_map(fn (array $row): string => implode(';', $row), xlsxRows($disk->path((string) $export->file_path))));

    expect($content)->not->toContain('TRACK-1');

    if ($shown) {
        expect($content)->toContain('+79990002233', 'unique@example.test', 'улица Тестовая, 7');
        // NF-177: a value that looks like a formula gets an apostrophe in the table.
        $format === ExchangeOrdersFormat::Xlsx
            ? expect($content)->toContain("'=Ирина Уникальная", "'+79990002233")
            : expect($content)->toContain('ООО Уникум', '7700000000', 'город Тестовый');

        return;
    }

    foreach (['Уникальная', 'Ирины', '9990002233', 'unique@', 'Тестовая', 'Позвоните', 'Уникум', '7700000000', 'город Тестовый'] as $value) {
        expect($content)->not->toContain($value);
    }
})->with([
    'xlsx, off' => [ExchangeOrdersFormat::Xlsx, false, true, false],
    'xlsx, no policy' => [ExchangeOrdersFormat::Xlsx, true, false, false],
    'xlsx, on' => [ExchangeOrdersFormat::Xlsx, true, true, true],
    'xml, off' => [ExchangeOrdersFormat::CommerceMl, false, true, false],
    'xml, no policy' => [ExchangeOrdersFormat::CommerceMl, true, false, false],
    'xml, on' => [ExchangeOrdersFormat::CommerceMl, true, true, true],
]);

it('leaves the mark and the position where they were when the file cannot be built (IX-09)', function (): void {
    ordersOn(['exchange_orders_schedule' => ExchangeOrdersSchedule::Hourly]);
    $order = exportedOrder();
    // A plain file where the folder has to be.
    File::ensureDirectoryExists(dirname(app(ExchangePaths::class)->out()));
    File::put(app(ExchangePaths::class)->out(), 'not a folder');

    $this->travel(2)->minutes();
    $this->artisan('shop:integrations')->assertSuccessful();

    $export = Export::query()->sole();
    expect($export->status)->toBe(ExportStatus::Failed)
        ->and($export->file_path)->toBeNull()
        ->and(Storage::disk(ExportManager::DISK)->allFiles('exports'))->toBe([])
        ->and($order->fresh()->exchange_exported_at)->toBeNull()
        ->and(cursor())->toBeNull()
        ->and(ExchangeRun::query()->sole()->state)->toBe(ExchangeRunState::Failed)
        ->and(ExchangeRun::query()->sole()->message_key)->toBe('integrations.exchange.orders.run.schedule_failed');

    File::delete(app(ExchangePaths::class)->out());
});

it('writes the folder files by the schedule and keeps the newest ones (IX-09)', function (): void {
    ordersOn(['exchange_orders_schedule' => ExchangeOrdersSchedule::Hourly, 'exchange_orders_keep' => 2, 'exchange_orders_format' => ExchangeOrdersFormat::CommerceMl]);
    $out = app(ExchangePaths::class)->out();
    $names = fn (): array => array_values(array_map('basename', glob($out.'/*') ?: []));
    $order = exportedOrder();

    $this->travel(2)->minutes();
    $this->artisan('shop:integrations')->assertSuccessful();
    expect($names())->toBe(['orders-20270301-1202.xml'])
        ->and(commerceMlDocuments((string) file_get_contents($out.'/orders-20270301-1202.xml'))[0]['number'])->toBe($order->number)
        ->and(cursor())->toBe(['2027-03-01 12:00:00', $order->id]);

    // Not due yet; then due with nothing new.
    $order->touch();
    $this->travel(30)->minutes();
    $this->artisan('shop:integrations')->assertSuccessful();
    expect($names())->toHaveCount(1);

    foreach (range(1, 3) as $hour) {
        $this->travel(1)->hours();
        $order->touch();
        $this->travel(2)->minutes();
        $this->artisan('shop:integrations')->assertSuccessful();
    }

    expect($names())->toBe(['orders-20270301-1436.xml', 'orders-20270301-1538.xml']);

    $this->travel(2)->hours();
    $this->artisan('shop:integrations')->assertSuccessful();
    expect(ExchangeRun::query()->latest('id')->first()->state)->toBe(ExchangeRunState::Unchanged);

    // shop:cleanup trims the folder to the limit too.
    app(IntegrationSettings::class)->fill(['exchange_orders_keep' => 1])->save();
    $this->artisan('shop:cleanup')->assertSuccessful();
    expect($names())->toBe(['orders-20270301-1538.xml']);
});

it('exports once a day by the daily schedule (IX-09)', function (): void {
    ordersOn(['exchange_orders_schedule' => ExchangeOrdersSchedule::Daily]);
    $order = exportedOrder();

    $this->travel(2)->minutes();
    $this->artisan('shop:integrations');
    $order->touch();
    $this->travel(5)->hours();
    $this->artisan('shop:integrations');
    expect(Export::query()->count())->toBe(1);

    $this->travelTo('2027-03-02 00:09:00');
    $this->artisan('shop:integrations');
    expect(Export::query()->count())->toBe(2);
});

it('continues a long export in the next file (IX-09, NF-175)', function (): void {
    ordersOn(['exchange_orders_format' => ExchangeOrdersFormat::CommerceMl]);
    Queue::fake();
    $admin = User::factory()->admin()->create();
    DB::table('orders')->insert(array_map(fn (int $i): array => [
        'uuid' => (string) Str::uuid(), 'number' => 'Z-'.$i, 'type' => 'order', 'status' => 'confirmed', 'customer_name' => 'x', 'customer_phone' => '+70000000000',
        'delivery_price' => '0.00', 'consent_at' => now(), 'consent_ip' => '127.0.0.1', 'user_agent' => 'Pest', 'created_at' => now(), 'updated_at' => now(),
    ], range(1, ExchangeOrdersExports::MAX_ORDERS + 1)));

    $first = exportNow($admin);
    app(ExchangeOrdersExports::class)->build($first->id);

    $second = Export::query()->latest('id')->first();
    expect($first->fresh()->rows)->toBe(ExchangeOrdersExports::MAX_ORDERS)->and($second->id)->not->toBe($first->id)->and($second->params['part'])->toBe(2);

    app(ExchangeOrdersExports::class)->build($second->id);
    expect($second->fresh()->rows)->toBe(1)->and(Export::query()->count())->toBe(2);
});

it('offers «Выгрузить сейчас» to those with both rights and shows the block and the journal (IX-09, IX-10)', function (): void {
    ordersOn();
    $order = exportedOrder();
    $this->travel(2)->minutes();

    $this->actingAs(staffWith(['exchange.view', 'exchange.manage']));
    Livewire::test(ListExchangeSources::class)->assertActionHidden('export_orders')->assertSee('Выгрузка заказов')->assertSee('Контакты покупателей не передаются');
    expect(fn () => app(ExchangeOrdersExports::class)->request(staffWith(['exchange.view', 'orders.export'])))->toThrow(AuthorizationException::class);

    $clerk = staffWith(['exchange.view', 'exchange.manage', 'orders.export', 'exports.view']);
    $this->actingAs($clerk);
    Livewire::test(ListExchangeSources::class)->callAction('export_orders')->assertNotified('Выгрузка поставлена в очередь: файл появится в разделе «Выгрузки».');

    $export = Export::query()->sole();
    expect($export->user_id)->toBe($clerk->id)->and(exportedNumbers($export))->toBe([$order->number]);
    $this->get(route('admin.exports.download', $export))->assertOk();
    Livewire::test(ListExchangeRuns::class)->assertSee('Выгрузка заказов')->assertSee('Кнопкой')->assertTableActionVisible('file', ExchangeRun::query()->sole());
    Livewire::test(ListExports::class)->assertCanSeeTableRecords([$export])->assertTableColumnStateSet('filters', 'Обмен: изменившиеся заказы', $export);
    Livewire::test(ListExchangeSources::class)->callAction('export_orders')->assertNotified('Изменившихся заказов после прошлой выгрузки нет.');
});

it('keeps the badge «выкл.» only while the exchange does nothing (IX-01)', function (): void {
    exchangeOn(['exchange_import_enabled' => false]);
    expect(ExchangeSourceResource::getNavigationBadge())->toBe('выкл.');
    ordersOn();
    expect(ExchangeSourceResource::getNavigationBadge())->toBeNull();

    $this->actingAs(User::factory()->admin()->create());
    ordersOn(['exchange_orders_enabled' => false]);
    Livewire::test(ListExchangeSources::class)->assertSee('Выгрузка заказов выключена')->assertActionHidden('export_orders');
});

it('uses no floating point in the exchange services (NF-180)', function (): void {
    foreach (File::allFiles(app_path('Services/Integrations/Exchange')) as $file) {
        $code = preg_replace('#//.*|/\*.*?\*/#s', '', $file->getContents());
        expect(preg_match('/\(float\)|floatval|\bfloat\s+\$(?!deadline)|round\(/', (string) $code))->toBe(0, $file->getFilename());
    }
});
