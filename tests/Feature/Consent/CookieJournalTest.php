<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\CookieBannerMode;
use App\Enums\CookieCategory;
use App\Enums\CookieConsentAction;
use App\Enums\CookieConsentChannel;
use App\Enums\CookieConsentSource;
use App\Enums\ExportType;
use App\Filament\Pages\Settings\ManageLegalSettings;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Pages\Settings\ManageSeoSettings;
use App\Filament\Resources\CookieConsents\CookieConsentResource;
use App\Filament\Resources\CookieConsents\Pages\ListCookieConsents;
use App\Models\AdminAuditEntry;
use App\Models\CookieConsent;
use App\Models\CookieConsentText;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Consent\ConsentState;
use App\Services\Consent\CookieStatus;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\CustomerExportService;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\ExportPlan;
use App\Services\System\Cleanup;
use App\Services\System\EnvironmentChecker;
use App\Settings\CustomerSettings;
use App\Settings\LegalSettings;
use App\Settings\MarketingSettings;
use App\Settings\SeoSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Cookie consent journal and admin (TZ 45.8, CK-14…CK-17).
 */
function journalMode(array $values = []): void
{
    legalSettings(['cookie_mode' => CookieBannerMode::Choice, 'cookie_banner_enabled' => true, 'cookie_journal_enabled' => true, 'cookie_journal_seen' => true, ...$values]);
}

it('writes nothing while the journal is off (CK-14)', function (): void {
    legalSettings(['cookie_mode' => CookieBannerMode::Choice]);
    $this->get('/')->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->post('/cookie-consent', ['choice' => 'all'])->assertRedirect();

    expect(DB::getQueryLog())->toBe([])->and(CookieConsent::query()->count())->toBe(0);
});

it('writes one line per change, with a masked address and the text once (CK-14)', function (): void {
    journalMode(['cookie_choice_text' => 'Текст баннера']);
    $send = function (?string $current, array $data): void {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->withHeader('User-Agent', str_repeat('a', 400));
        (function (): void {
            $this->unencryptedCookies = [];
        })->call($this);
        $current === null ?: $this->withUnencryptedCookie(ConsentState::COOKIE, $current);
        $this->post('/cookie-consent', $data)->assertRedirect();
    };

    $send(null, ['choice' => 'all']);
    $send('2.1.1', ['choice' => 'all']); // The same choice: nothing.
    $send('2.1.1', ['choice' => 'save']); // Withdrawal.
    $send('2.0.0', ['choice' => 'save', 'analytics' => '1']);
    $send(null, ['choice' => 'necessary']);

    $rows = CookieConsent::query()->orderBy('id')->get();
    expect($rows->map(fn (CookieConsent $row): CookieConsentAction => $row->action)->all())->toBe([
        CookieConsentAction::AcceptAll, CookieConsentAction::Withdraw, CookieConsentAction::Custom, CookieConsentAction::Necessary,
    ])->and($rows[0]->ip)->toBe('203.0.113.0')->and(mb_strlen((string) $rows[0]->user_agent))->toBe(255)
        ->and($rows[0]->customer_id)->toBeNull()->and($rows[0]->source)->toBe(CookieConsentSource::Banner)
        ->and($rows[0]->channel)->toBe(CookieConsentChannel::Site)->and(CookieConsentText::query()->count())->toBe(1)
        ->and($rows[0]->text_hash)->toBe(CookieConsentText::query()->value('hash'))
        ->and(CookieConsentText::query()->value('body'))->toContain('Текст баннера');

    $this->post('/cookie-consent/page', ['choice' => 'all']);
    expect(CookieConsent::query()->latest('id')->first()->source)->toBe(CookieConsentSource::Page);
});

it('records the customer with at most three queries, and masks IPv6 to /48 (CK-14, CK-17)', function (): void {
    journalMode();
    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);
    $this->get('/')->assertOk();
    nextRequest();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:abcd:12::1'])->postJson('/cookie-consent', ['choice' => 'all'])->assertOk();

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(3)
        ->and(CookieConsent::query()->sole()->customer_id)->toBe($customer->id)
        ->and(CookieConsent::query()->sole()->ip)->toBe('2001:db8:abcd::');
});

it('saves the choice even when the journal cannot be written (CK-17)', function (): void {
    journalMode();
    Schema::rename('cookie_consents', 'cookie_consents_gone');
    Log::spy();

    $this->post('/cookie-consent', ['choice' => 'all'])->assertPlainCookie(ConsentState::COOKIE, '2.1.1');

    Schema::rename('cookie_consents_gone', 'cookie_consents');
});

it('does not record a choice made in a preview (CK-13)', function (): void {
    journalMode();
    previewAs($this, guestGroup());
    $this->post('/cookie-consent', ['choice' => 'all']);

    expect(CookieConsent::query()->count())->toBe(0);
});

it('removes old lines and unused texts, only once the journal was on (CK-15, NF-165)', function (): void {
    $old = CookieConsentText::factory()->create();
    $used = CookieConsentText::factory()->create();
    CookieConsent::factory()->create(['text_hash' => $old->hash, 'created_at' => now()->subDays(40)]);
    CookieConsent::factory()->create(['text_hash' => $used->hash, 'created_at' => now()->subDays(20)]);
    $run = fn (): array => app(Cleanup::class)->run(microtime(true) + 30);

    DB::enableQueryLog();
    expect($run()['cookie_consents'])->toBe(0)
        ->and(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'cookie_consent'))->count())->toBe(0);

    legalSettings(['cookie_journal_seen' => true, 'cookie_journal_days' => 30]);

    expect($run()['cookie_consents'])->toBe(1)->and(CookieConsent::query()->count())->toBe(1)
        ->and(CookieConsentText::query()->pluck('hash')->all())->toBe([$used->hash]);
});

it('anonymizes the lines with the customer and keeps the choice (CK-15, NF-168)', function (): void {
    legalSettings(['cookie_journal_seen' => true]);
    $customer = Customer::factory()->create();
    CookieConsent::factory()->create(['customer_id' => $customer->id, 'user_agent' => 'UA']);

    app(CustomerAnonymizer::class)->anonymize($customer);

    $row = CookieConsent::query()->sole();
    expect($row->customer_id)->toBeNull()->and($row->ip)->toBeNull()->and($row->user_agent)->toBeNull()->and($row->analytics)->toBeTrue();
});

it('adds the customer\'s lines to the XLSX export of the customer (CK-15)', function (): void {
    legalSettings(['cookie_journal_seen' => true]);
    $customer = Customer::factory()->create();
    Order::factory()->create(['customer_id' => $customer->id]);
    CookieConsent::factory()->create(['customer_id' => $customer->id]);
    $path = tempnam(sys_get_temp_dir(), 'x');

    app(CustomerOrdersExporter::class)->writeXlsx($customer, ['with_items' => false, 'from' => '', 'until' => '', 'types' => [], 'statuses' => []], $path);

    $zip = new ZipArchive;
    $zip->open($path);
    expect($zip->getFromName('xl/workbook.xml'))->toContain('Согласия на cookie');
    $zip->close();
    unlink($path);
});

it('counts the journal lines when choosing between the request and the queue (CX-04, CK-15)', function (): void {
    legalSettings(['cookie_journal_seen' => true]);
    $settings = app(CustomerSettings::class);
    $settings->export_sync_xlsx_max = 3;
    $settings->save();
    $plan = fn (Customer $customer): ExportPlan => app(CustomerExportService::class)->plan(
        $customer, ExportType::CustomerOrdersXlsx, ['with_items' => false, 'from' => '2000-01-01', 'until' => '2100-01-01', 'types' => [], 'statuses' => []],
    );
    $customer = Customer::factory()->create();
    Order::factory()->create(['customer_id' => $customer->id]);
    CookieConsent::factory()->count(2)->create(['customer_id' => $customer->id]);
    $alone = Customer::factory()->create();
    CookieConsent::factory()->count(3)->create(['customer_id' => $alone->id]);

    expect($plan($customer)->sync)->toBeTrue()->and($plan($alone)->sync)->toBeTrue();

    CookieConsent::factory()->create(['customer_id' => $customer->id]);
    CookieConsent::factory()->create(['customer_id' => $alone->id]);

    expect($plan($customer)->sync)->toBeFalse()->and($plan($customer)->error)->toBeNull()
        ->and($plan($alone)->sync)->toBeFalse()->and($plan($alone)->error)->toBeNull();
});

it('writes every line with the masked address, the browser and the agreed text, over several chunks (CK-15)', function (): void {
    legalSettings(['cookie_journal_seen' => true]);
    $customer = Customer::factory()->create();
    Order::factory()->create(['customer_id' => $customer->id]);
    $text = fn (string $banner) => CookieConsentText::factory()->create([
        'hash' => hash('sha256', $banner),
        'body' => json_encode(['banner' => $banner, 'necessary' => 'Н', 'analytics' => 'А', 'marketing' => 'Р'], JSON_UNESCAPED_UNICODE),
    ])->hash;
    $first = $text('Первый текст');
    $second = $text('Второй текст');

    foreach (range(1, 5) as $i) {
        CookieConsent::factory()->create([
            'customer_id' => $customer->id, 'ip' => '203.0.113.0', 'user_agent' => '=UA '.$i, 'text_hash' => $i < 5 ? $first : $second,
        ]);
    }

    CookieConsent::factory()->create(['customer_id' => $customer->id, 'ip' => null, 'user_agent' => null, 'text_hash' => str_repeat('0', 64)]);
    CookieConsent::factory()->create(['user_agent' => 'Чужой']);
    $path = tempnam(sys_get_temp_dir(), 'x');
    DB::flushQueryLog();
    DB::enableQueryLog();

    (new CustomerOrdersExporter(consentChunk: 2))->writeXlsx($customer, ['with_items' => false, 'from' => '', 'until' => '', 'types' => [], 'statuses' => []], $path);

    // One query for the texts per chunk, not per line.
    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'cookie_consent_texts')))->toHaveCount(3);

    $reader = new Reader;
    $reader->open($path);
    $rows = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        if ($sheet->getName() === __('cookies.journal.sheet')) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
    }

    $reader->close();
    unlink($path);

    expect($rows)->toHaveCount(7)
        ->and(array_slice($rows[0], 6))->toBe(['IP (обрезанный)', 'Браузер', 'Текст согласия'])
        ->and(array_slice($rows[1], 6, 2))->toBe(['203.0.113.0', "'=UA 1"])
        ->and($rows[1][8])->toContain('Баннер: Первый текст')->toContain('Реклама: Р')
        ->and($rows[5][8])->toContain('Второй текст')
        ->and($rows[6][8])->toBe('Текст не найден.');
});

it('gives a customer without any order the consent lines in the Excel export (CK-15)', function (): void {
    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);
    $send = fn (string $format): TestResponse => $this->post(route('customer.exports.store'), ['from' => '2026-01-01', 'until' => '2026-01-31', 'format' => $format]);

    // Nothing to export without lines, or while the journal was never on.
    $send('xlsx')->assertSessionHasErrors(['export' => __('customer_export.errors.empty')]);
    CookieConsent::factory()->create(['customer_id' => $customer->id, 'created_at' => now()->subYear()]);
    $send('xlsx')->assertSessionHasErrors(['export' => __('customer_export.errors.empty')]);

    legalSettings(['cookie_journal_seen' => true]);
    $send('pdf')->assertSessionHasErrors(['export' => __('customer_export.errors.consents_xlsx')]);

    $response = $send('xlsx')->assertOk()->assertDownload();
    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    expect($zip->getFromName('xl/workbook.xml'))->toContain('Согласия на cookie');
    $zip->close();

    // A customer with orders keeps the usual «nothing for this period» answer.
    Order::factory()->create(['customer_id' => $customer->id, 'created_at' => now()->subYears(2)]);
    $send('xlsx')->assertSessionHasErrors(['export' => __('customer_export.errors.empty')]);
});

it('shows the journal only with the right and once it was on, read only (CK-15, NF-164)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    expect(CookieConsentResource::canViewAny())->toBeFalse();

    legalSettings(['cookie_journal_seen' => true]);
    expect(CookieConsentResource::canViewAny())->toBeTrue()->and(CookieConsentResource::canCreate())->toBeFalse();

    $text = CookieConsentText::factory()->create(['body' => '{"banner":"Виденный текст"}', 'hash' => hash('sha256', 'a')]);
    $row = CookieConsent::factory()->create(['text_hash' => $text->hash, 'action' => CookieConsentAction::AcceptAll]);

    Livewire::test(ListCookieConsents::class)->assertCanSeeTableRecords([$row])->assertSee('приняли всё — 1')
        ->mountAction(TestAction::make('text')->table($row))->assertMountedActionModalSee('Виденный текст');

    $this->actingAs(staffWith(['orders.view']));
    expect(CookieConsentResource::canViewAny())->toBeFalse();
});

it('saves the cookie settings, marks the journal and records the change without texts (CK-16)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageLegalSettings::class)
        ->fillForm(['cookie_mode' => CookieBannerMode::Choice->value])
        ->fillForm(['cookie_choice_text' => 'Новый текст', 'cookie_journal_enabled' => true, 'cookie_cleanup_names' => ['_ym_uid', 'ad:marketing']])
        ->call('save')->assertHasNoFormErrors();

    $legal = app(LegalSettings::class)->refresh();
    expect($legal->cookie_mode)->toBe(CookieBannerMode::Choice)->and($legal->cookie_journal_seen)->toBeTrue()
        ->and($legal->cookie_cleanup_names)->toBe(['_ym_uid', 'ad:marketing']);
    $entry = AdminAuditEntry::query()->where('action', AuditAction::CookieSettingsChanged->value)->sole();
    expect($entry->data['fields'])->toContain('cookie_mode', 'cookie_choice_text')->and(json_encode($entry->data))->not->toContain('Новый');

    Livewire::test(ManageLegalSettings::class)->fillForm(['cookie_cleanup_names' => ['bad name']])->call('save')->assertHasFormErrors();
    Livewire::test(ManageLegalSettings::class)->assertSee('Сейчас работает режим')->assertSee('покажите их юристу');
});

it('keeps the categories of the pasted code and the forced consent of the counter (CK-08, CK-09, CK-16)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    setSettings(SeoSettings::class, ['head_code' => '<i></i>']);

    Livewire::test(ManageSeoSettings::class)->assertDontSee('Проверьте категорию')->assertFormFieldIsHidden('head_code_category')->call('save');

    legalSettings(['cookie_mode' => CookieBannerMode::Choice]);
    Livewire::test(ManageSeoSettings::class)->assertSee('Проверьте категорию')
        ->fillForm(['head_code_category' => CookieCategory::Marketing->value])->call('save')->assertHasNoFormErrors();
    expect(app(SeoSettings::class)->refresh()->head_code_category)->toBe(CookieCategory::Marketing);

    metrika(['metrika_require_consent' => false]);
    Livewire::test(ManageMarketingSettings::class)->assertFormFieldIsDisabled('metrika_require_consent')->assertFormSet(['metrika_require_consent' => true])
        ->call('save')->assertHasNoFormErrors();
    expect(app(MarketingSettings::class)->refresh()->metrika_require_consent)->toBeFalse();
});

it('previews the banner for those who may see the legal settings (CK-16)', function (): void {
    $url = route('admin.cookie-banner.preview');
    $this->get($url)->assertRedirect();

    $this->actingAs(staffWith(['orders.view']))->get($url)->assertForbidden();
    legalSettings(['cookie_mode' => CookieBannerMode::Choice]);
    $this->actingAs(User::factory()->admin()->create())->get($url)->assertOk()->assertSee('Только необходимые');
});

it('reports the choice mode to the doctor (CK, NF-171)', function (): void {
    $check = fn () => collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'cookie_choice');
    expect($check())->toBeNull();

    legalSettings(['cookie_mode' => CookieBannerMode::Choice, 'cookie_banner_enabled' => false]);
    CookieConsent::factory()->create(['text_hash' => hash('sha256', 'gone')]);

    expect($check()->value)->toContain('баннер выключен')->toContain('без сохранённого текста: 1');
});

it('warns about the default texts of the choice, which all carry the mark (CK-16)', function (): void {
    $legal = app(LegalSettings::class);
    $texts = ['cookie_choice_text', 'cookie_necessary_text', 'cookie_analytics_text', 'cookie_marketing_text'];

    foreach ($texts as $text) {
        expect($legal->{$text})->toContain(CookieStatus::UNCHECKED_MARK);
    }

    expect(app(CookieStatus::class)->warnings())->toContain(__('cookies.admin.warn_texts'));

    // Each text of the choice banner alone keeps the warning; with all of them rewritten it is gone.
    $defaults = array_map(fn (string $text): string => $legal->{$text}, $texts);
    $rewritten = array_fill_keys($texts, 'Свой');

    foreach (array_keys($rewritten) as $i => $key) {
        legalSettings([...$rewritten, $key => $defaults[$i]]);
        expect(app(CookieStatus::class)->warnings())->toContain(__('cookies.admin.warn_texts'));
    }

    legalSettings($rewritten);
    expect(app(CookieStatus::class)->warnings())->not->toContain(__('cookies.admin.warn_texts'));
});
