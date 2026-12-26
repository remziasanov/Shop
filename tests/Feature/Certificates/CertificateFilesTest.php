<?php

declare(strict_types=1);

use App\Enums\CertificateBasis;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\GiftCertificateBatches\Pages\ListGiftCertificateBatches;
use App\Jobs\ExportCertificateBatchPdf;
use App\Models\AdminAuditEntry;
use App\Models\Export;
use App\Models\GiftCertificateBatch;
use App\Models\User;
use App\Services\Certificates\CertificateBatchService;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificatePdf;
use App\Services\Export\CertificateBatchExporter;
use App\Services\Export\ExportManager;
use App\Services\Themes\ActiveTheme;
use App\Settings\GeneralSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/** GC-30, GC-34, GC-32, NF-150: the PDF, the list export and the batch files. */
beforeEach(function (): void {
    Storage::fake('local');
    certificatesOn();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

function certificateExportRows(Export $export): array
{
    return SimpleExcelReader::create(Storage::disk('local')->path((string) $export->file_path))->getRows()->all();
}

it('draws the PDF with the colors of the active theme, the code and the terms (GC-30)', function (): void {
    $general = app(GeneralSettings::class);
    $general->shop_name = 'Лавка';
    $general->save();
    $certificate = issueCertificate(['recipientName' => 'Анна', 'message' => 'С праздником'], $this->admin);
    $code = app(CertificateCode::class)->format(certificateCode($certificate));
    $theme = app(ActiveTheme::class)->saved();

    $text = fn (string $line): array => ['size' => 8.5, 'lines' => [$line]];
    $html = view('pdf.certificate', [
        'cards' => [['number' => $certificate->number, 'amount' => '1 000 ₽', 'code' => $code, 'expires' => '31.12.2027', 'recipient' => $text('Анна'), 'message' => $text('С праздником')]],
        'colors' => $theme->colors, 'radius' => $theme->shape['radius'], 'shop' => $text('Лавка'), 'logo' => null, 'site' => 'https://shop.test', 'checkUrl' => 'https://shop.test/gift-card', 'terms' => $text('Условия'),
    ])->render();

    expect($html)->toContain($code, $theme->colors['primary'], $theme->colors['ink'], 'Анна', 'Условия');

    $pdf = app(CertificatePdf::class)->render([['certificate' => $certificate, 'code' => certificateCode($certificate)]]);
    expect($pdf)->toStartWith('%PDF-');
});

it('downloads the PDF with the reveal right and journals it (GC-32)', function (): void {
    $certificate = issueCertificate([], $this->admin);
    $response = $this->get(route('admin.certificates.pdf', ['certificate' => $certificate->id]))->assertOk();

    expect($response->getContent())->toStartWith('%PDF-')->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(AdminAuditEntry::query()->where('action', 'certificate.code_revealed')->firstOrFail()->data)->toEqual(['number' => $certificate->number, 'method' => 'pdf']);
});

it('exports the list without any code (GC-34)', function (): void {
    $certificate = issueCertificate(['recipientName' => '=cmd', 'recipientEmail' => 'a@example.test'], $this->admin);
    $code = certificateCode($certificate);

    $export = app(ExportManager::class)->request(ExportType::Certificates, [], $this->admin);
    $dump = json_encode(certificateExportRows($export), JSON_UNESCAPED_UNICODE);

    expect($export->rows)->toBe(1)->and($dump)->toContain($certificate->number, $certificate->code_tail)
        ->not->toContain($code)->not->toContain(app(CertificateCode::class)->format($code))->not->toContain($certificate->code_hash)
        ->and(fn () => app(ExportManager::class)->request(ExportType::Certificates, [], User::factory()->manager()->create()))->toThrow(AuthorizationException::class);
});

it('builds the files of a batch with codes for the author and reveal holders only, 24 hours (GC-30)', function (): void {
    $author = staffWith(['gift_certificates.view', 'gift_certificates.create']);
    $batch = app(CertificateBatchService::class)->create($author, 'П', 3, 100000, null, CertificateBasis::Gift, 'Акция');
    $manager = User::factory()->manager()->create();
    $exports = app(ExportManager::class);

    expect(fn () => $exports->request(ExportType::CertificateBatchXlsx, ['batch_id' => $batch->id], $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => $exports->request(ExportType::CertificateBatchPdf, ['batch_id' => $batch->id], null))->toThrow(AuthorizationException::class);

    $table = $exports->request(ExportType::CertificateBatchXlsx, ['batch_id' => $batch->id], $author)->refresh();
    $pdf = $exports->request(ExportType::CertificateBatchPdf, ['batch_id' => $batch->id, 'offset' => 0], $author)->refresh();

    $codes = array_column(certificateExportRows($table), __('certificates.export.columns.full_code'));
    expect($codes)->toHaveCount(3)->and($codes[0])->toMatch('/^\w{4}-\w{4}-\w{4}-\w{4}$/')
        ->and(Storage::disk('local')->get((string) $pdf->file_path))->toStartWith('%PDF-')
        ->and($pdf->file_path)->toEndWith('.pdf');

    // Neither another staff member with the journal right nor the Manager downloads them.
    $this->actingAs(staffWith(['exports.view', 'gift_certificates.view']))->get(route('admin.exports.download', $table))->assertForbidden();
    $this->actingAs($author)->get(route('admin.exports.download', $table))->assertOk();
    $this->actingAs(staffWith(['gift_certificates.view', 'gift_certificates.reveal']))->get(route('admin.exports.download', $pdf))->assertOk();
    expect(AdminAuditEntry::query()->where('action', 'certificate.code_revealed')->count())->toBe(2);

    $this->travel(23)->hours();
    $exports->purgeOlderThan();
    expect($table->refresh()->file_path)->not->toBeNull();

    $this->travel(2)->hours();
    $exports->purgeOlderThan();
    expect($table->refresh()->file_path)->toBeNull()->and($pdf->refresh()->file_path)->toBeNull();
});

it('keeps codes out of the export journal (GC-30)', function (): void {
    $batch = app(CertificateBatchService::class)->create($this->admin, 'П', 2, 10000, null, CertificateBasis::Gift, 'Акция');
    app(ExportManager::class)->request(ExportType::CertificateBatchXlsx, ['batch_id' => $batch->id], $this->admin);

    expect(Export::query()->firstOrFail()->params)->toBe(['batch_id' => $batch->id]);
});

it('refuses a file with codes after 24 hours even before the cleanup removes it (GC-30)', function (): void {
    $batch = app(CertificateBatchService::class)->create($this->admin, 'П', 2, 10000, null, CertificateBasis::Gift, 'Акция');
    $table = app(ExportManager::class)->request(ExportType::CertificateBatchXlsx, ['batch_id' => $batch->id], $this->admin)->refresh();
    $list = app(ExportManager::class)->request(ExportType::Certificates, [], $this->admin)->refresh();

    $this->travel(23)->hours();
    $this->get(route('admin.exports.download', $table))->assertOk();
    Livewire::test(ListExports::class)->assertTableActionVisible('download', $table);

    $this->travel(2)->hours();
    $this->get(route('admin.exports.download', $table))->assertForbidden();
    Livewire::test(ListExports::class)->assertTableActionHidden('download', $table)->assertTableActionVisible('download', $list);
    expect($table->refresh()->file_path)->not->toBeNull();
});

it('splits the PDF of a batch into files of 25 and announces them once (GC-30)', function (): void {
    Queue::fake();
    $batches = app(CertificateBatchService::class);
    $batch = $batches->create($this->admin, 'П', 60, 10000, null, CertificateBasis::Gift, 'Акция');
    $batches->run($batch->id);

    Livewire::test(ListGiftCertificateBatches::class)->callTableAction('batch_pdf', $batch->refresh())->assertNotified();

    expect(Export::query()->orderBy('id')->get()->map(fn (Export $export): array => $export->params)->all())
        // MySQL returns the keys of a JSON column in its own order.
        ->toEqual([['batch_id' => $batch->id, 'offset' => 0], ['batch_id' => $batch->id, 'offset' => 25], ['batch_id' => $batch->id, 'offset' => 50]]);
    Queue::assertPushed(ExportCertificateBatchPdf::class, 3);
});

it('leaves the export failed when the worker of the job died (GC-30, NF-150)', function (): void {
    config(['queue.default' => 'database']);
    $batch = GiftCertificateBatch::factory()->create(['issued_by_user_id' => $this->admin->id]);
    $export = app(ExportManager::class)->request(ExportType::CertificateBatchPdf, ['batch_id' => $batch->id, 'offset' => 0], $this->admin);
    // A worker killed by the memory limit: the job stays reserved, the export «processing».
    $export->update(['status' => ExportStatus::Processing]);
    DB::table('jobs')->update(['attempts' => 1, 'reserved_at' => now()->subMinutes(10)->getTimestamp()]);

    Artisan::call('queue:work', ['--once' => true]);

    expect($export->refresh()->status)->toBe(ExportStatus::Failed)->and(DB::table('failed_jobs')->count())->toBe(1);
});

it('reads the codes of a batch without a query per certificate (GC-30)', function (): void {
    $batch = app(CertificateBatchService::class)->create($this->admin, 'П', 30, 10000, null, CertificateBasis::Gift, 'Акция');
    $path = Storage::disk('local')->path('table.xlsx');
    DB::enableQueryLog();

    app(CertificateBatchExporter::class)->exportTable(['batch_id' => $batch->id], $path);

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(2);
});
