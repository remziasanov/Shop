<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Models\CompanyMember;
use App\Models\TelegramAccount;
use Tests\Support\A11yDom;

require_once __DIR__.'/../../../Support/a11y.php';
require_once __DIR__.'/../../../Support/telegram_miniapp.php';

/*
 * NF-181: the new storefront pages pass the accessibility linters, in the site and in the Telegram mode (TH-06 lints
 * their templates in tests/Feature/Themes).
 */

beforeEach(function (): void {
    $this->withoutVite();
    companiesOn();
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
});

it('has no markup problems on the pages of companies and the checkout', function (bool $telegram): void {
    $owner = makeCustomer();
    $company = companyOf($owner, ['name' => 'ООО «Ромашка»']);
    addMember($company, makeCustomer());
    CompanyMember::factory()->create(['customer_company_id' => $company->id, 'customer_id' => null, 'status' => CompanyMemberStatus::Invited, 'invited_email' => 'x@example.com']);
    signInCustomer($this, $owner->refresh());

    if ($telegram) {
        $this->withSession(tgSession(TelegramAccount::factory()->create(['telegram_user_id' => 777, 'customer_id' => $owner->id, 'customer_auth_version' => $owner->auth_version])));
    }

    $this->post('/cart/add', ['product_id' => sellable()->id, 'qty' => 1]);

    foreach (['/account', '/account/company', '/account/companies/'.$company->id, '/checkout', '/account/orders'] as $url) {
        nextRequest();
        $page = (string) $this->get($url)->assertOk()->getContent();
        expect(A11yDom::lint($page))->toBe([], $url)->and($page)->toContain('data-buying-as');
    }
})->with(['site' => false, 'telegram' => true]);

it('has no markup problems on the invitation page', function (): void {
    // The header's mobile menu exists only with categories.
    sellable();
    $token = str_repeat('b', 48);
    $company = companyOf(makeCustomer());
    CompanyMember::factory()->create(['customer_company_id' => $company->id, 'customer_id' => null, 'status' => CompanyMemberStatus::Invited, 'invited_email' => 'x@example.com'])
        ->forceFill(['invite_token_hash' => hash('sha256', $token), 'invite_expires_at' => now()->addDay()])->save();

    foreach ([$token, 'nothing'] as $value) {
        $page = (string) $this->get('/account/company-invitations/'.$value)->assertOk()->getContent();
        expect(A11yDom::lint($page))->toBe([])->and($page)->toContain('no-referrer');
    }
});

it('names a quoted company in the invitation without adding quotes around it', function (): void {
    $lead = __('b2b.companies.invitation.lead', ['company' => 'ООО «Ромашка»', 'role' => 'Закупщик']);

    expect($lead)->toContain(': ООО «Ромашка».')->not->toContain('««')->not->toContain('»»');
});

it('keeps «Покупаю как» to the width of the page column below it (CO-05)', function (): void {
    $css = (string) file_get_contents(resource_path('css/app.css'));

    // Every column width of the account pages has its rule.
    foreach (glob(resource_path('views/storefront/account/{credit,companies,company-show,orders,index,contract-prices,profile}.blade.php'), GLOB_BRACE) as $view) {
        preg_match('/mx-auto w-full max-w-([a-z0-9]+)/', (string) file_get_contents($view), $width);

        expect($css)->toContain('main:has(> .max-w-'.$width[1].') > [data-buying-as]');
    }
});
