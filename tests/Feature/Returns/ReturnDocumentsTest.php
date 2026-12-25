<?php

declare(strict_types=1);

use App\Enums\ExportType;
use App\Models\Customer;
use App\Models\Export;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\ExportManager;
use App\Services\Export\OrdersExporter;
use App\Services\Warehouse\WarehousePdfRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/payments.php';

beforeEach(function (): void {
    returnsOn();
    Storage::fake('local');
});

it('prints the statement of a draft with the seller, the buyer and the amount in words (RT-22)', function (): void {
    legalSettings(['seller_details' => 'ИП Иванов И. И., ИНН 000000000000']);
    $order = soldOrder([[sellable(['name' => 'Футболка', 'sku' => 'TS-1']), 1, '1791.00']]);
    $order->forceFill(['customer_name' => 'Анна Петрова', 'customer_phone' => '+79001112233'])->save();
    $draft = draftReturn($order, [0 => 1]);

    $text = pdfText(app(WarehousePdfRenderer::class)->returnStatement($draft->load('order')));

    expect($text)->toContain('ИП Иванов', 'Анна Петрова', '+79001112233', 'Паспорт', 'Адрес', 'Футболка', 'TS-1', 'Прошу вернуть', 'Одна тысяча семьсот девяносто один')
        ->toContain(__('returns.pdf.accepted'));
});

it('prints without name and phone after the account is anonymized (RT-22, RT-24)', function (): void {
    $customer = Customer::factory()->create();
    $order = soldOrder([[sellable(), 1, '100.00']]);
    $order->forceFill(['customer_id' => $customer->id, 'customer_name' => 'Анна Петрова', 'customer_phone' => '+79001112233'])->save();
    $return = returned($order, [0 => 1]);
    app(CustomerAnonymizer::class)->anonymize($customer);

    $text = pdfText(app(WarehousePdfRenderer::class)->returnStatement($return->fresh()->load('order')));

    expect($text)->not->toContain('Анна')->not->toContain('79001112233')->not->toContain(CustomerAnonymizer::DELETED_NAME);
});

it('gives the statement only with returns.view, without caching, and 404 while returns are off (RT-22, NF-111)', function (): void {
    $return = draftReturn(soldOrder([[sellable(), 1, '100.00']]), [0 => 1]);
    $url = route('admin.returns.pdf', $return);

    $this->get($url)->assertRedirect();
    $this->actingAs(staffWith(['orders.view', 'dashboard.view']))->get($url)->assertForbidden();
    $this->actingAs(returnAdmin());
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    warehouse(['returns_enabled' => false]);
    $this->get($url)->assertNotFound();
});

it('limits the statements of one person to ten a minute (NF-111)', function (): void {
    $return = draftReturn(soldOrder([[sellable(), 1, '100.00']]), [0 => 1]);
    $this->actingAs(returnAdmin());

    for ($i = 0; $i < 10; $i++) {
        $this->get(route('admin.returns.pdf', $return))->assertOk();
    }

    $this->get(route('admin.returns.pdf', $return))->assertStatus(429);
});

it('exports the list of returns without the buyer and only with the rights (RT-23)', function (): void {
    $order = soldOrder([[sellable(['name' => '=cmd', 'sku' => 'X-1']), 2, '100.00']], ['delivery_price' => '50.00']);
    $order->forceFill(['customer_name' => 'Анна Петрова', 'customer_phone' => '+79001112233'])->save();
    returned($order, [0 => 1], ['delivery_refund' => '50']);
    $manager = app(ExportManager::class);

    expect(fn () => $manager->request(ExportType::Returns, [], staffWith(['returns.view', 'orders.view'])))->toThrow(AuthorizationException::class);

    $export = $manager->request(ExportType::Returns, [], returnAdmin());
    $rows = returnsXlsx(Storage::disk('local')->path((string) $export->file_path))[__('returns.export.sheet')];

    expect($export->rows)->toBe(2)
        ->and(collect($rows)->flatten()->implode('|'))->toContain($order->number, "'=cmd", __('returns.export.delivery'))
        ->not->toContain('Анна')->not->toContain('79001112233');

    warehouse(['returns_enabled' => false]);
    expect(returnAdmin()->can('view', Export::query()->find($export->id)))->toBeFalse()
        ->and(fn () => $manager->request(ExportType::Returns, [], returnAdmin()))->toThrow(AuthorizationException::class);
});

it('adds the columns to the export of requests only while returns are on (RT-23)', function (bool $on): void {
    returned(soldOrder([[sellable(), 2, '100.00']]), [0 => 1]);
    warehouse(['returns_enabled' => $on]);
    $path = sys_get_temp_dir().'/'.uniqid('o-', true).'.xlsx';

    app(OrdersExporter::class)->export([], $path);
    $rows = returnsXlsx($path)[__('admin_orders.export.sheet')];
    @unlink($path);

    expect(in_array(__('admin_orders.export.columns.returned_qty'), $rows[0], true))->toBe($on);

    if ($on) {
        expect(array_slice($rows[1], -3))->toBe([1, 100, __('returns.state.partial')]);
    }
})->with([true, false]);
