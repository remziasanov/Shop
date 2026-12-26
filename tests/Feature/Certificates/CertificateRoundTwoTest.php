<?php

declare(strict_types=1);

use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\User;
use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificatePdf;
use App\Services\Certificates\CertificatePersonalData;
use App\Services\Certificates\CertificateService;
use App\Settings\GeneralSettings;
use App\Settings\LoyaltySettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The findings of the second review of part 1a (N1…N4, N6).
 */
beforeEach(function (): void {
    certificatesOn();
});

/** The pages and the bytes of the PDF of one new certificate. */
function certificatePdfOf(array $data = [], bool $batch = false): array
{
    $certificate = issueCertificate($data);
    $pdf = app(CertificatePdf::class)->render([['certificate' => $certificate->refresh(), 'code' => certificateCode($certificate)]], $batch);

    return [preg_match_all('#/Type /Page\b#', $pdf), strlen($pdf)];
}

/** A noisy truecolor picture with transparency: the heaviest kind of logo. */
function noisyLogo(int $width, int $height): void
{
    Storage::fake('public');
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);

    for ($x = 0; $x < $width; $x++) {
        for ($y = 0; $y < $height; $y++) {
            imagesetpixel($image, $x, $y, imagecolorallocatealpha($image, random_int(0, 255), random_int(0, 255), random_int(0, 255), random_int(0, 90)));
        }
    }

    ob_start();
    imagepng($image);
    Storage::disk('public')->put('logo.png', (string) ob_get_clean());
    $general = app(GeneralSettings::class);
    $general->logo = 'logo.png';
    $general->save();
}

it('keeps a certificate on one page with every text at its longest (N2, GC-30)', function (string $filler): void {
    noisyLogo(600, 600);
    $fill = fn (int $length): string => mb_substr(str_repeat($filler, 1000), 0, $length);
    $settings = app(LoyaltySettings::class);
    $settings->certificate_terms = $fill(1000);
    $settings->certificate_balance_page = true;
    $settings->save();
    $general = app(GeneralSettings::class);
    $general->shop_name = $fill(150);
    $general->save();

    [$pages] = certificatePdfOf(['message' => $fill(500), 'recipientName' => $fill(100)]);

    expect($pages)->toBe(1);
})->with(['words' => ['Поздравляем с праздником и желаем счастья! '], 'wide letters' => ['ЩЮШ ЖМФ '], 'many lines' => ["Щ\n"], 'one word' => ['Щ']]);

it('repeats only a light logo on the pages: a heavy one becomes a small JPEG (N1)', function (): void {
    noisyLogo(2400, 300);
    $logo = (new ReflectionMethod(CertificatePdf::class, 'logo'))->invoke(app(CertificatePdf::class), '#ffffff');

    expect($logo)->toStartWith('data:image/jpeg;base64,')
        ->and(strlen((string) $logo))->toBeLessThan((int) (CertificatePdf::LOGO_MAX_BYTES * 1.4));
});

it('subsets the fonts of a single certificate and not of a batch file (N6)', function (): void {
    [, $single] = certificatePdfOf();
    [, $batch] = certificatePdfOf(batch: true);

    expect($single)->toBeLessThan(150_000)->and($batch)->toBeGreaterThan(500_000);
});

it('empties the gifts sent to an address by their ids, not by a locking update over lower() (N3)', function (): void {
    $certificate = issueCertificate(['recipientEmail' => 'Gift@Example.test', 'recipientName' => 'Анна']);
    DB::enableQueryLog();

    app(CertificatePersonalData::class)->anonymize(Customer::factory()->create(), 'gift@example.test');

    $updates = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_starts_with($sql, 'update') && str_contains($sql, 'gift_certificates'));
    expect($updates->filter(fn (string $sql): bool => str_contains($sql, 'lower(')))->toBeEmpty()
        ->and($certificate->refresh()->recipient_name)->toBeNull()->and($certificate->recipient_email)->toBeNull();
});

it('burns what had lapsed before money comes back to a certificate not yet expired by the run (N4, GC-24)', function (): void {
    certificatesOn(['certificate_restore_days' => 30]);
    $certificate = issueCertificate(['amount' => 100000]);
    $ledger = app(CertificateLedger::class);
    $ledger->redeem($certificate->id, 60000);
    GiftCertificate::query()->whereKey($certificate->id)->update(['expires_at' => now()->subDay()]);

    $ledger->post($certificate->id, CertificateOperation::Restore, 60000);

    $certificate->refresh();
    expect($certificate->balance)->toBe('600.00')
        ->and($certificate->status)->toBe(GiftCertificateStatus::Active)
        ->and($certificate->expires_at->toDateString())->toBe(now()->addDays(30)->toDateString())
        ->and($certificate->transactions()->where('kind', 'expire')->value('amount'))->toEqual(-400)
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
});

it('lets «Продлить» give back an earlier burn after a return has moved the term (N4, GC-26)', function (): void {
    certificatesOn(['certificate_restore_days' => 30]);
    $admin = User::factory()->admin()->create();
    $certificate = issueCertificate(['amount' => 100000], $admin);
    $ledger = app(CertificateLedger::class);
    $ledger->redeem($certificate->id, 60000);
    // The term passes: the run burns the rest; a return then brings money back with a row of 0 that moves the term.
    GiftCertificate::query()->whereKey($certificate->id)->update(['expires_at' => now()->subDay()]);
    $this->artisan('shop:loyalty')->assertSuccessful();
    $ledger->post($certificate->id, CertificateOperation::Restore, 60000);
    $this->travel(40)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect($certificate->refresh()->status)->toBe(GiftCertificateStatus::Expired);

    app(CertificateService::class)->extend($admin, $certificate, now()->addYear(), $certificate->version);

    // 400 burnt first and 600 burnt later.
    expect($certificate->refresh()->balance)->toBe('1000.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
});
