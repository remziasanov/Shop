<?php

declare(strict_types=1);

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Jobs\ExportReturns;
use App\Models\Customer;
use App\Models\Export;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\ExportManager;
use App\Services\Export\OrdersExporter;
use App\Services\Warehouse\WarehousePdfRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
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

it('builds a list of returns longer than the sync limit in the queue (RT-23)', function (): void {
    foreach (range(1, 3) as $number) {
        returned(soldOrder([[sellable(['sku' => 'Q-'.$number]), 1, '100.00']]), [0 => 1]);
    }
    config(['shop.export_sync_limit' => 2]);
    Queue::fake();
    $manager = app(ExportManager::class);

    $export = $manager->request(ExportType::Returns, [], returnAdmin());

    expect($export->status)->toBe(ExportStatus::Queued)->and($export->file_path)->toBeNull();
    Queue::assertPushed(ExportReturns::class, fn (ExportReturns $job): bool => $job->exportId === $export->id && $job->timeout <= 40);

    Queue::pushed(ExportReturns::class)->sole()->handle($manager);
    $export->refresh();
    $rows = returnsXlsx(Storage::disk('local')->path((string) $export->file_path))[__('returns.export.sheet')];

    expect($export->status)->toBe(ExportStatus::Completed)->and($export->rows)->toBe(3)->and($rows)->toHaveCount(4)
        ->and(collect($rows)->flatten()->implode('|'))->toContain('Q-1', 'Q-2', 'Q-3');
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

/**
 * What stands next to and under a label of the statement, read from the drawing operators of its page: the other texts of
 * the same line and the heights (points below the baseline) of the horizontal rules that follow.
 *
 * @return array{texts: list<string>, rules: list<float>}
 */
function returnBlankField(string $pdf, string $label, float $depth): array
{
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);

    foreach ($streams[1] as $raw) {
        $content = @gzuncompress($raw) ?: @gzuncompress($raw."\r");

        if ($content === false) {
            continue;
        }

        preg_match_all('/BT ([\d.]+) ([\d.]+) Td \/F\d+ [\d.]+ Tf\s+\[\(((?:\\\\.|[^\\\\)])*)\)\] TJ ET/s', $content, $texts, PREG_SET_ORDER);
        $decoded = array_map(fn (array $text): array => [(float) $text[2], mb_convert_encoding(pdfUnescape($text[3]), 'UTF-8', 'UTF-16BE')], $texts);

        foreach ($decoded as [$y, $value]) {
            if ($value !== $label) {
                continue;
            }

            preg_match_all('/^([\d.]+) ([\d.]+) m ([\d.]+) ([\d.]+) l S/m', $content, $lines, PREG_SET_ORDER);
            $rules = [];

            foreach ($lines as $line) {
                $below = $y - (float) $line[2];

                if ($line[2] === $line[4] && $below > 0 && $below <= $depth && (float) $line[3] - (float) $line[1] > 100) {
                    $rules[] = round($below, 1);
                }
            }

            return [
                'texts' => array_values(array_map(fn (array $t): string => $t[1], array_filter($decoded, fn (array $t): bool => abs($t[0] - $y) < 1 && $t[1] !== $label))),
                'rules' => $rules,
            ];
        }
    }

    throw new RuntimeException('No label «'.$label.'» in the PDF.');
}

it('leaves the passport, the address and the bank requisites as empty ruled lines (RT-22)', function (): void {
    $order = soldOrder([[sellable(), 1, '100.00']]);
    $order->forceFill(['delivery_address' => 'г. Тестоград, ул. Примерная, 1'])->save();
    $pdf = app(WarehousePdfRenderer::class)->returnStatement(draftReturn($order, [0 => 1])->load('order'));

    foreach (['passport', 'address'] as $field) {
        $blank = returnBlankField($pdf, __('returns.pdf.'.$field), 8);
        expect($blank['texts'])->toBe([])->and($blank['rules'])->toHaveCount(1);
    }

    expect(returnBlankField($pdf, __('returns.pdf.account'), 50)['rules'])->toHaveCount(3)
        ->and(pdfText($pdf))->not->toContain('Тестоград');
});
