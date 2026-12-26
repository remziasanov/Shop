<?php

declare(strict_types=1);

use App\Enums\CertificateBasis;
use App\Models\GiftCertificate;
use App\Models\User;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificateService;
use App\Services\Certificates\IssueData;
use App\Settings\LoyaltySettings;

/**
 * Switches certificates on (the admin switch is locked until part 1b, so tests write the settings).
 *
 * @param  array<string, mixed>  $values
 */
function certificatesOn(array $values = []): LoyaltySettings
{
    $settings = app(LoyaltySettings::class);

    foreach (['certificates_enabled' => true, ...$values] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * A certificate issued through the service.
 *
 * @param  array<string, mixed>  $data  named arguments of IssueData
 */
function issueCertificate(array $data = [], ?User $actor = null): GiftCertificate
{
    $actor ??= User::factory()->admin()->create();

    return app(CertificateService::class)->issue($actor, new IssueData(...$data + [
        'amount' => 100000, 'basis' => CertificateBasis::Gift, 'reason' => 'Тест', 'expiresAt' => now()->addYear(),
    ]));
}

/** The clear code of a certificate, for the assertions that look for it. */
function certificateCode(GiftCertificate $certificate): string
{
    return app(CertificateCode::class)->decrypt($certificate);
}
