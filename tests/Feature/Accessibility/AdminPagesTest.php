<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\MySecurity;
use App\Services\Certificates\CertificateGrants;
use App\Settings\HelpSettings;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\A11yDom;

require_once __DIR__.'/../../Support/a11y.php';
require_once __DIR__.'/../../Support/certificates.php';
require_once __DIR__.'/../../Support/security.php';

/*
 * AX-18: the project's own admin pages and templates. Filament's components are accepted as they are (D-388): only
 * what is ours is linted as a whole document; the panel pages are checked as fragments for names and references.
 */

it('finds no markup problems on the own admin pages (AX-18)', function (): void {
    certificatesOn(['certificates_page_enabled' => true]);
    $admin = securityAdmin();
    $shop = a11yShop();
    $certificate = issueCertificate(actor: $admin);
    $order = $shop['customer']->orders()->firstOrFail();
    $this->actingAs($admin);
    app(CertificateGrants::class)->put($certificate->id, CertificateGrants::SCREEN, $admin->id, true);
    // HN-15: while the help is on the cron page redirects to its article; the own page is linted with the help off.
    $help = app(HelpSettings::class);
    $help->center_enabled = false;
    $help->save();

    $pages = [
        'cron help' => route('admin.help.cron'),
        'order print' => route('admin.orders.print', $order),
        'certificate search' => route('admin.certificates.find-form'),
        'certificate code' => route('admin.certificates.code', ['certificate' => $certificate->id]),
    ];
    $problems = [];

    foreach ($pages as $name => $url) {
        $response = $this->get($url);
        expect($response->getStatusCode().' '.$name)->toBe('200 '.$name);

        foreach (A11yDom::lint((string) $response->getContent(), skipLink: false) as $problem) {
            $problems[] = $name.': '.$problem;
        }
    }

    expect($problems)->toBe([]);
});

it('labels the second step of the sign-in and asks for a one-time code (AX-18)', function (): void {
    securitySettings(['two_factor_enabled' => true]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = securityAdmin(['password' => 'correct-horse-battery']);
    giveSecondStep($admin);

    $component = Livewire::test(Login::class)
        ->fillForm(['email' => $admin->email, 'password' => 'correct-horse-battery'])
        ->call('authenticate');

    $html = $component->html();

    expect($html)->toContain('autocomplete="one-time-code"')->toContain('inputmode="numeric"')
        ->and(A11yDom::lint($html, page: false))->toBe([]);
});

it('keeps «Безопасность входа» labelled with column headers (AX-18)', function (): void {
    securitySettings(['two_factor_enabled' => true, 'sign_in_journal_enabled' => true, 'sign_in_journal_seen' => true]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(securityAdmin());

    expect(A11yDom::lint(Livewire::test(MySecurity::class)->html(), page: false))->toBe([]);
});

it('announces the «set up the code» strip (AX-18)', function (): void {
    expect(view('filament.partials.two-factor-grace', ['days' => 3, 'url' => '#'])->render())->toContain('role="status"');
});
