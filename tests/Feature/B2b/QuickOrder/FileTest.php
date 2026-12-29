<?php

declare(strict_types=1);

use App\Enums\QuickOrderUploadStatus;
use App\Exceptions\QuickOrderFileException;
use App\Jobs\ProcessQuickOrderFile;
use App\Livewire\Storefront\QuickOrder;
use App\Models\Cart;
use App\Models\QuickOrderUpload;
use App\Services\Cart\CartService;
use App\Services\Cart\QuickOrderFile;
use App\Services\Cart\QuickOrderUploads;
use App\Services\System\Cleanup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * QO-03, QO-06: files.
 */

beforeEach(function (): void {
    quickOrderOn();
    Storage::fake('local');
});

/** @return list<array{sku: string, qty: int|null, bad: bool}> */
function quickFileRows(string $path): array
{
    $file = app(QuickOrderFile::class);
    $file->assertSafe($path);

    return array_map(
        fn (array $row): array => ['sku' => $row['sku'], 'qty' => $row['qty'], 'bad' => $row['bad']],
        iterator_to_array($file->rows($path), false),
    );
}

function quickCsvUpload(int $rows, string $name = 'a.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "Артикул;Количество\n".implode("\n", array_map(fn (int $i): string => "F-{$i};{$i}", range(1, $rows))));
}

it('finds the columns by their headers or takes the first two (QO-03)', function (): void {
    expect(quickFileRows(quickXlsx([['Название', 'Кол-во', 'Артикул'], ['x', 3, 'A-1'], ['y', 2.0, 'A-2'], ['z', 'два', 'A-3'], ['', 1, '']])))->toBe([
        ['sku' => 'A-1', 'qty' => 3, 'bad' => false],
        ['sku' => 'A-2', 'qty' => 2, 'bad' => false],
        ['sku' => 'A-3', 'qty' => null, 'bad' => true],
    ])->and(quickFileRows(quickXlsx([['A-1', 5], ['A-2', null]])))->toBe([
        ['sku' => 'A-1', 'qty' => 5, 'bad' => false],
        ['sku' => 'A-2', 'qty' => null, 'bad' => false],
    ]);
});

it('reads CSV in Windows-1251, one column as typed lines and formulas as their stored values (QO-03)', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($path, mb_convert_encoding("Артикул,Количество\nКр-1,2\n", 'Windows-1251', 'UTF-8'));
    expect(quickFileRows($path))->toBe([['sku' => 'Кр-1', 'qty' => 2, 'bad' => false]]);

    file_put_contents($path, "A-1 5\nA-2\n");
    expect(quickFileRows($path))->toBe([['sku' => 'A-1', 'qty' => 5, 'bad' => false], ['sku' => 'A-2', 'qty' => null, 'bad' => false]]);
});

it('takes a small file at once and shows the lines (QO-03)', function (): void {
    $customer = quickCustomer();
    signInCustomer($this, $customer);
    sellable(['sku' => 'F-1']);

    $this->post('/quick-order/file', ['file' => quickCsvUpload(3)])->assertRedirect('/quick-order')->assertSessionHas('quick_order.rows');
    $this->get('/quick-order')->assertOk()->assertSee('data-quick-order-line="ready"', false)->assertSee('F-1');

    expect(QuickOrderUpload::query()->count())->toBe(0)->and(Storage::disk('local')->files('quick-order'))->toBe([]);
});

it('reads a file of 500 rows in steps of 200 and deletes it afterwards (QO-03)', function (): void {
    Queue::fake();
    $customer = quickCustomer();
    signInCustomer($this, $customer);

    $this->post('/quick-order/file', ['file' => quickCsvUpload(500)])->assertRedirect('/quick-order');
    $upload = QuickOrderUpload::query()->firstOrFail();

    expect($upload->rows_total)->toBe(500)->and($upload->customer_id)->toBe($customer->id)
        ->and($upload->status)->toBe(QuickOrderUploadStatus::Pending)->and($upload->path)->toMatch('#^quick-order/[0-9a-f-]{36}\.upload$#');
    Queue::assertPushed(ProcessQuickOrderFile::class, 1);

    $component = Livewire::test(QuickOrder::class);
    $component->assertSee('data-quick-order-progress', false);

    $uploads = app(QuickOrderUploads::class);
    $done = [];

    do {
        $started = microtime(true);
        $more = $uploads->process($upload->id);
        expect(microtime(true) - $started)->toBeLessThan(20.0);
        $done[] = $upload->refresh()->rows_done;
    } while ($more);

    expect($done)->toBe([200, 400, 500])->and($upload->status)->toBe(QuickOrderUploadStatus::Done)
        ->and(Storage::disk('local')->exists($upload->path))->toBeFalse();

    $component->call('checkUpload')->assertSet('uploadId', null);
    expect($component->get('rows'))->toHaveCount(500);
});

it('queues the next step itself (QO-03)', function (): void {
    Queue::fake();
    $customer = quickCustomer();
    signInCustomer($this, $customer);
    $this->post('/quick-order/file', ['file' => quickCsvUpload(300)]);
    $upload = QuickOrderUpload::query()->firstOrFail();

    (new ProcessQuickOrderFile($upload->id))->handle(app(QuickOrderUploads::class));

    Queue::assertPushed(ProcessQuickOrderFile::class, 2);
});

it('processes one file of a customer at a time (QO-03)', function (): void {
    Queue::fake();
    signInCustomer($this, quickCustomer());
    $this->post('/quick-order/file', ['file' => quickCsvUpload(300)])->assertSessionHasNoErrors();

    $this->post('/quick-order/file', ['file' => quickCsvUpload(300)])->assertSessionHasErrors('file');
    expect(QuickOrderUpload::query()->count())->toBe(1);
});

it('gives a guest upload to the cart it was made with only (QO-03)', function (): void {
    Queue::fake();
    quickOrderOn(['quick_order_guests' => true]);
    $cart = Cart::factory()->create();

    $this->withCookie(CartService::COOKIE, $cart->token)->post('/quick-order/file', ['file' => quickCsvUpload(300)]);
    $upload = QuickOrderUpload::query()->firstOrFail();
    $uploads = app(QuickOrderUploads::class);
    $request = fn (?string $token) => tap(request()->duplicate(), fn ($r) => $token === null ? $r->cookies->remove('cart') : $r->cookies->set('cart', $token));

    expect($upload->cart_id)->toBe($cart->id)
        ->and($uploads->find($upload->id, $request($cart->token)))->not->toBeNull()
        ->and($uploads->find($upload->id, $request(Cart::factory()->create()->token)))->toBeNull()
        ->and($uploads->find($upload->id, $request(null)))->toBeNull();
});

it('reports a failed processing (QO-03)', function (): void {
    Queue::fake();
    signInCustomer($this, quickCustomer());
    $this->post('/quick-order/file', ['file' => quickCsvUpload(300)]);
    $upload = QuickOrderUpload::query()->firstOrFail();
    $component = Livewire::test(QuickOrder::class);

    (new ProcessQuickOrderFile($upload->id))->failed(null);

    $component->call('checkUpload')->assertHasErrors('upload');
    expect(Storage::disk('local')->files('quick-order'))->toBe([]);
});

it('refuses too many rows, too big, empty and missing files (QO-03)', function (): void {
    quickOrderOn(['quick_order_file_rows' => 5]);
    signInCustomer($this, quickCustomer());

    foreach ([quickCsvUpload(6), UploadedFile::fake()->create('big.xlsx', 2049), UploadedFile::fake()->createWithContent('e.csv', "Артикул;Количество\n"), null] as $file) {
        $this->post('/quick-order/file', ['file' => $file])->assertRedirect('/quick-order')->assertSessionHasErrors('file');
    }

    expect(QuickOrderUpload::query()->count())->toBe(0);
});

it('refuses a zip bomb, a foreign archive and a binary file named .xlsx before reading (QO-03, NF-177)', function (): void {
    $archive = function (array $entries): string {
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $path;
    };
    $binary = (string) tempnam(sys_get_temp_dir(), 'bin');
    file_put_contents($binary, "\xD0\xCF\x11\xE0\0\0\0\0old");
    $many = ['xl/workbook.xml' => '<a/>'];

    foreach (range(1, 50) as $i) {
        $many["x{$i}.xml"] = (string) $i;
    }

    foreach ([
        'bomb' => $archive(['xl/workbook.xml' => '<a/>', 'xl/worksheets/sheet1.xml' => str_repeat('0', 5_000_000)]),
        'entries' => $archive($many),
        'traversal' => $archive(['xl/workbook.xml' => '<a/>', '../evil' => 'x']),
        'not a workbook' => $archive(['a.txt' => 'x']),
        'binary' => $binary,
    ] as $path) {
        expect(fn () => app(QuickOrderFile::class)->assertSafe($path))->toThrow(QuickOrderFileException::class);
    }
});

it('offers a sample file (QO-03)', function (): void {
    signInCustomer($this, quickCustomer());

    $response = $this->get('/quick-order/sample')->assertOk();
    expect(quickFileRows($response->baseResponse->getFile()->getPathname()))->toHaveCount(2);
});

it('removes uploads after 24 hours and orphaned files (QO-03)', function (): void {
    $disk = Storage::disk('local');
    $disk->put('quick-order/old.upload', 'x');
    $disk->put('quick-order/orphan.upload', 'x');
    $disk->put('quick-order/new.upload', 'x');
    touch($disk->path('quick-order/orphan.upload'), now()->subDays(2)->getTimestamp());
    QuickOrderUpload::factory()->create(['path' => 'quick-order/old.upload', 'created_at' => now()->subHours(25)]);
    $kept = QuickOrderUpload::factory()->create(['path' => 'quick-order/new.upload']);

    $summary = app(Cleanup::class)->run(microtime(true) + 30);

    expect($summary['quick_order_uploads'])->toBe(1)->and(QuickOrderUpload::query()->pluck('id')->all())->toBe([$kept->id])
        ->and($disk->files('quick-order'))->toBe(['quick-order/new.upload']);
});
