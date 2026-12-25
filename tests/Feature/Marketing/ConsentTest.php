<?php

declare(strict_types=1);

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerVerificationCode;
use App\Models\MarketingConsent;
use App\Models\MarketingConsentText;
use App\Models\Order;
use App\Models\Page;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\CustomerAuthService;
use App\Services\Marketing\ConsentAdmin;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\ConsentSummary;
use App\Services\Marketing\ConsentTexts;
use App\Services\Marketing\DeliveryFailures;
use App\Services\Marketing\MarketingEligibility;
use App\Services\Marketing\MarketingRetention;
use App\Services\Marketing\UnsubscribeLinks;
use App\Services\Telegram\Handlers\StartCommand;
use App\Services\Telegram\TelegramUpdateHandler;
use App\Settings\ReengagementSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
 * SB-01…SB-15: consent to advertising and the refusal of it.
 */

beforeEach(function (): void {
    $this->withoutVite();
    Mail::fake();
});

/** Registers and confirms through the storefront; returns the customer. */
function registerAndConfirm(array $overrides = []): Customer
{
    test()->post(route('customer.register.store'), registrationBody($overrides))->assertRedirect(route('customer.confirm'));
    test()->post(route('customer.confirm.store'), ['code' => lastSentCode()]);

    return Customer::query()->where('email', 'ivan.test@example.com')->firstOrFail();
}

it('shows nothing while the switch is off (SB-01, SB-15)', function (): void {
    $this->get(route('customer.register'))->assertDontSee('data-marketing-consent', false);

    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);
    $this->get(route('customer.notifications'))->assertDontSee('data-marketing-block', false);

    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])->assertDontSee(__('consent.admin.section'));

    app(ConsentService::class)->grant($customer, MarketingConsentSource::Account);
    expect($customer->fresh()->marketing_email_at)->toBeNull();
});

it('asks on registration with a separate unticked box and grants both channels only when ticked (SB-04, SB-05)', function (): void {
    marketingSettings();
    $page = Page::factory()->create(['slug' => 'soglasie']);
    marketingSettings(['consent_page_id' => $page->id]);

    $this->get(route('customer.register'))->assertSee('name="marketing"', false)->assertSee(route('page.show', 'soglasie'))
        ->assertDontSee('name="marketing" type="checkbox" value="1" checked', false);

    $customer = registerAndConfirm(['marketing' => '1']);
    $rows = MarketingConsent::query()->orderBy('id')->get();

    expect($customer->marketing_email_at)->not->toBeNull()
        ->and($customer->marketing_telegram_at)->not->toBeNull()
        ->and($rows->pluck('channel.value')->all())->toBe(['email', 'telegram'])
        ->and($rows[0]->source)->toBe(MarketingConsentSource::Registration)
        ->and($rows[0]->ip)->toBe('127.0.0.1')
        ->and($rows[0]->consent_text_id)->toBe(app(ConsentTexts::class)->currentId())
        ->and($rows[0]->email_key)->toBe(ConsentService::emailKey('ivan.test@example.com'));
});

it('registers without the box and ignores a forged value (SB-04)', function (): void {
    marketingSettings();

    $this->post(route('customer.register.store'), registrationBody(['marketing' => 'email']))->assertSessionHasErrors('marketing');
    $customer = registerAndConfirm();

    expect($customer->marketing_email_at)->toBeNull()->and(MarketingConsent::query()->count())->toBe(0)
        ->and($customer->consent_at)->not->toBeNull();
});

it('asks at checkout only a signed-in customer without consent (SB-04, D-291)', function (): void {
    marketingSettings();
    sales(['stock_tracking' => true, 'min_order_amount' => 0]);
    resetFormGuard();
    $product = sellable(['stock_qty' => 5]);

    livewireWithCart(CheckoutForm::class, cartWith($product))->assertDontSee('data-marketing-consent', false);

    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);
    $this->get(route('account'))->assertOk();
    $cart = cartWith($product);
    $cart->forceFill(['customer_id' => $customer->id])->save();
    $component = livewireWithCart(CheckoutForm::class, $cart);
    $component->assertSee('data-marketing-consent', false)->assertSet('marketingConsent', false);
    $this->travel(5)->seconds();
    fillCheckout($component)->set('marketingConsent', true)->call('submit')->assertHasNoErrors()->assertRedirect();

    expect($customer->fresh()->marketing_email_at)->not->toBeNull()
        ->and(MarketingConsent::query()->where('source', MarketingConsentSource::Checkout->value)->count())->toBe(2);

    $this->get(route('account'))->assertOk();
    CartItem::factory()->forProduct(sellable(['stock_qty' => 5]))->create(['cart_id' => $cart->id]);
    livewireWithCart(CheckoutForm::class, $cart)->assertDontSee('data-marketing-consent', false);
});

it('switches each channel in the cabinet, at once and journalled (SB-06, SB-03)', function (): void {
    marketingSettings();
    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);

    $this->get(route('customer.notifications'))->assertSee('data-marketing-block', false)->assertSee(__('consent.cabinet.telegram_hint'));
    $this->post(route('customer.marketing.update'), ['channel' => 'email', 'enabled' => '1'])->assertRedirect();

    expect($customer->fresh()->marketing_email_at)->not->toBeNull()->and($customer->fresh()->marketing_telegram_at)->toBeNull();
    $this->get(route('customer.notifications'))->assertSee(__('consent.cabinet.given', ['date' => now()->format('d.m.Y')]));

    $this->post(route('customer.marketing.update'), ['channel' => 'email', 'enabled' => '0']);
    // Repeating the same action writes nothing.
    $this->post(route('customer.marketing.update'), ['channel' => 'email', 'enabled' => '0']);

    expect($customer->fresh()->marketing_email_at)->toBeNull()->and(MarketingConsent::query()->count())->toBe(2);
    $this->post(route('customer.marketing.update'), ['channel' => 'sms', 'enabled' => '1'])->assertSessionHasErrors('channel');

    for ($i = 0; $i < 10; $i++) {
        $response = $this->post(route('customer.marketing.update'), ['channel' => 'email', 'enabled' => '1']);
    }

    $response->assertStatus(429);
});

it('only shows a button on GET and refuses on POST (SB-07)', function (): void {
    marketingSettings();
    $customer = consenting(telegram: true);
    $url = UnsubscribeLinks::email($customer, 7);

    $this->get($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertDontSee($customer->email)->assertDontSee('data-metrika', false);
    expect($customer->fresh()->marketing_email_at)->not->toBeNull();

    $this->post($url)->assertOk()->assertSee(__('consent.unsubscribe.done'));
    $row = MarketingConsent::query()->sole();

    expect($customer->fresh()->marketing_email_at)->toBeNull()
        ->and($customer->fresh()->marketing_telegram_at)->not->toBeNull()
        ->and($row->source)->toBe(MarketingConsentSource::UnsubscribeLink)
        ->and($row->marketing_message_id)->toBe(7);

    // Repeating it gives the same page.
    $this->post($url)->assertOk();
    expect(MarketingConsent::query()->count())->toBe(1);
});

it('accepts the one-click POST of a mail service without CSRF, whatever the switches say (SB-07)', function (): void {
    $customer = consenting();

    $this->post(UnsubscribeLinks::email($customer), ['List-Unsubscribe' => 'One-Click'])->assertOk();

    expect($customer->fresh()->marketing_email_at)->toBeNull()
        ->and(MarketingConsent::query()->sole()->source)->toBe(MarketingConsentSource::ListUnsubscribe)
        ->and(app(ReengagementSettings::class)->consent_enabled)->toBeFalse();

    expect(route('marketing.unsubscribe.store', ['uuid' => $customer->uuid]))->toContain('/unsubscribe/');
});

it('answers 404 to a wrong signature and an unknown customer alike (SB-07)', function (): void {
    marketingSettings();
    $customer = consenting();
    $other = consenting();

    $this->get(UnsubscribeLinks::email($customer).'x')->assertNotFound();
    $this->post(route('marketing.unsubscribe.store', ['uuid' => $customer->uuid]))->assertNotFound();
    $this->post(str_replace($other->uuid, $customer->uuid, UnsubscribeLinks::email($other)))->assertNotFound();
    $this->get(URL::signedRoute('marketing.unsubscribe', ['uuid' => '00000000-0000-0000-0000-000000000000']))->assertNotFound();

    expect($customer->fresh()->marketing_email_at)->not->toBeNull();
});

it('keeps the refusal page open while the shop is closed (SB-07)', function (): void {
    $customer = consenting();
    generalSettings(['shop_open' => false]);

    $this->get(UnsubscribeLinks::email($customer))->assertOk();
});

it('makes a new text version and keeps the old consents (SB-08)', function (): void {
    marketingSettings();
    $customer = Customer::factory()->create();
    app(ConsentService::class)->grant($customer, MarketingConsentSource::Account);
    $first = app(ConsentTexts::class)->currentId();

    marketingSettings(['consent_label' => 'Новый текст согласия']);
    $second = app(ConsentTexts::class)->sync();

    expect($second->id)->not->toBe($first)
        ->and(MarketingConsent::query()->pluck('consent_text_id')->unique()->all())->toBe([$first])
        ->and($customer->fresh()->marketing_email_at)->not->toBeNull();

    Cache::forget(ConsentSummary::CACHE_KEY);
    expect(app(ConsentSummary::class)->get())->toMatchArray(['email' => 1, 'telegram' => 1, 'both' => 1, 'refused' => 0, 'undeliverable' => 0, 'old_text' => 1]);
});

it('withdraws advertising by the Telegram button and by /stop, and /start does not return it (SB-09)', function (): void {
    marketingSettings();
    connectTelegramBot();
    $customer = consenting(telegram: true);
    $account = TelegramAccount::query()->firstOrFail();
    $from = ['id' => $account->telegram_user_id, 'is_bot' => false, 'first_name' => 'Ivan'];
    $message = queuedMessage($customer, MarketingChannel::Telegram);
    TelegramMessage::query()->create(['telegram_account_id' => $account->id, 'kind' => 'marketing', 'dedupe_key' => $message->dedupe_key, 'status' => 'sent', 'message_id' => 55]);

    $reply = app(TelegramUpdateHandler::class)->handle(['callback_query' => ['id' => '1', 'from' => $from, 'data' => 'mk:off', 'message' => ['message_id' => 55, 'chat' => ['id' => $from['id']]]]]);

    expect($reply['text'])->toBe(__('consent.telegram.opted_out'))
        ->and($customer->fresh()->marketing_telegram_at)->toBeNull()
        ->and($customer->fresh()->marketing_email_at)->not->toBeNull()
        ->and(MarketingConsent::query()->sole()->source)->toBe(MarketingConsentSource::TelegramButton)
        ->and(MarketingConsent::query()->sole()->marketing_message_id)->toBe($message->id)
        ->and($account->fresh()->notify_enabled)->toBeTrue();

    app(ConsentService::class)->grant($customer->fresh(), MarketingConsentSource::Account, [MarketingChannel::Telegram]);
    app(TelegramUpdateHandler::class)->handle(['message' => ['chat' => ['type' => 'private', 'id' => $from['id']], 'from' => $from, 'text' => '/stop']]);

    expect($customer->fresh()->marketing_telegram_at)->toBeNull()
        ->and($account->fresh()->notify_enabled)->toBeFalse()
        ->and(MarketingConsent::query()->where('source', MarketingConsentSource::TelegramStop->value)->count())->toBe(1);

    app(StartCommand::class)->handle($account->fresh(), '');
    expect($account->fresh()->notify_enabled)->toBeTrue()->and($customer->fresh()->marketing_telegram_at)->toBeNull();
});

it('lets staff withdraw but never give consent, and journals it (SB-10)', function (): void {
    marketingSettings();
    $customer = consenting();
    $actor = User::factory()->admin()->create();
    $this->actingAs($actor);

    expect(fn () => app(ConsentService::class)->grant($customer, MarketingConsentSource::Admin))->toThrow(InvalidArgumentException::class)
        ->and(method_exists(ConsentAdmin::class, 'grant'))->toBeFalse();

    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])
        ->assertSee(__('consent.admin.section'))
        ->callAction('revoke_consent', ['channel' => 'email', 'reason' => 'Письменная жалоба']);

    $row = MarketingConsent::query()->sole();
    expect($customer->fresh()->marketing_email_at)->toBeNull()
        ->and($row->source)->toBe(MarketingConsentSource::Admin)
        ->and($row->user_id)->toBe($actor->id)
        ->and($row->reason)->toBe('Письменная жалоба');

    $entry = DB::table('admin_audit_log')->where('action', 'marketing_consent.revoked_by_staff')->sole();
    expect((string) $entry->data)->not->toContain('жалоба')->not->toContain($customer->email);
});

it('refuses staff without the right (SB-10)', function (): void {
    marketingSettings();
    $customer = consenting();
    $viewer = staffWith(['dashboard.view', 'customers.view']);

    expect(fn () => app(ConsentAdmin::class)->revoke($viewer, $customer, MarketingChannel::Email, null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ConsentAdmin::class)->lookup(staffWith(['dashboard.view']), $customer->email))->toThrow(AuthorizationException::class);

    $this->actingAs($viewer);
    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])->assertActionHidden('revoke_consent');
});

it('finds the journal of an address, also after anonymization (SB-10, NF-122)', function (): void {
    marketingSettings();
    $customer = Customer::factory()->create(['email' => 'old.address@example.com']);
    app(ConsentService::class)->grant($customer, MarketingConsentSource::Account);
    app(CustomerAnonymizer::class)->anonymize($customer);
    $actor = staffWith(['dashboard.view', 'customers.view', 'settings.reengagement.view']);

    expect(app(ConsentAdmin::class)->lookup($actor, 'Old.Address@example.com'))->toHaveCount(2);
    $entry = DB::table('admin_audit_log')->where('action', 'marketing_consent.address_checked')->sole();
    expect((string) $entry->data)->not->toContain('address@');

    $this->actingAs($actor);
    Livewire::test(ManageReengagementSettings::class)->callAction('checkAddress', ['email' => 'old.address@example.com'])->assertNotified();
});

it('filters the customer list by consent (SB-10)', function (): void {
    marketingSettings();
    $yes = consenting();
    $no = Customer::factory()->create();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ListCustomers::class)->filterTable('marketing', 'email')->assertCanSeeTableRecords([$yes])->assertCanNotSeeTableRecords([$no]);
});

it('names one reason per case that forbids writing (SB-11)', function (): void {
    marketingSettings();
    $eligibility = app(MarketingEligibility::class);
    $check = fn (Customer $customer, MarketingChannel $channel = MarketingChannel::Email) => $eligibility->check($customer, $channel);
    $with = function (array $attributes, MarketingChannel $channel = MarketingChannel::Email) use ($check) {
        $customer = consenting(telegram: true);
        $customer->forceFill($attributes)->save();

        return $check($customer->fresh(), $channel);
    };

    expect($check(consenting()))->toBeNull()
        ->and($check(consenting(telegram: true), MarketingChannel::Telegram))->toBeNull()
        ->and($check(Customer::factory()->create()))->toBe(MarketingSkipReason::NoConsent)
        ->and($with(['email_verified_at' => null]))->toBe(MarketingSkipReason::EmailUnverified)
        ->and($with(['is_blocked' => true]))->toBe(MarketingSkipReason::Blocked)
        ->and($with(['deletion_requested_at' => now()]))->toBe(MarketingSkipReason::DeletionRequested)
        ->and($with(['anonymized_at' => now()]))->toBe(MarketingSkipReason::Anonymized)
        ->and($with(['marketing_email_failed_at' => now()]))->toBe(MarketingSkipReason::EmailUndeliverable);

    $noTelegram = consenting();
    $noTelegram->forceFill(['marketing_telegram_at' => now()])->save();
    expect($check($noTelegram, MarketingChannel::Telegram))->toBe(MarketingSkipReason::NoTelegram);

    foreach (['chat_started_at' => [null, MarketingSkipReason::ChatNotStarted], 'bot_blocked_at' => [now(), MarketingSkipReason::BotBlocked], 'notify_enabled' => [false, MarketingSkipReason::TelegramStopped]] as $column => [$value, $reason]) {
        $customer = consenting(telegram: true);
        $customer->telegramAccount->forceFill([$column => $value])->save();
        expect($check($customer->fresh(), MarketingChannel::Telegram))->toBe($reason);
    }

    marketingSettings(['consent_enabled' => false]);
    expect($check(consenting()))->toBe(MarketingSkipReason::ConsentDisabled);
});

it('stops an address after two refusals and clears the mark with a new address (SB-12, SB-13)', function (): void {
    marketingSettings();
    $customer = consenting();
    $failures = app(DeliveryFailures::class);

    $failures->rejected($customer->id);
    expect($customer->fresh()->marketing_email_failed_at)->toBeNull();
    $failures->delivered($customer->id);
    expect($customer->fresh()->marketing_email_failures)->toBe(0);

    $failures->rejected($customer->id);
    $failures->rejected($customer->id);
    expect($customer->fresh()->marketing_email_failed_at)->not->toBeNull()
        ->and($customer->fresh()->marketing_email_at)->not->toBeNull()
        ->and(MarketingConsent::query()->where('source', MarketingConsentSource::DeliveryFailed->value)->sole()->action)->toBe(MarketingConsentAction::Suspended);

    app(ConsentService::class)->recordEmailChange($customer->fresh());
    expect($customer->fresh()->marketing_email_failed_at)->toBeNull()->and($customer->fresh()->marketing_email_failures)->toBe(0);
});

it('keeps consent through the change of e-mail and journals the new address (SB-13)', function (): void {
    marketingSettings();
    $customer = Customer::factory()->create();
    app(ConsentService::class)->grant($customer, MarketingConsentSource::Account);
    $auth = app(CustomerAuthService::class);
    $auth->requestEmailChange($customer, 'new.address@example.com', '127.0.0.1', 'password-123');

    $auth->confirmEmailChange($customer, 'new.address@example.com', lastSentCode(), '127.0.0.1', app('session.store'));

    $row = MarketingConsent::query()->where('source', MarketingConsentSource::EmailChanged->value)->sole();
    expect($customer->fresh()->marketing_email_at)->not->toBeNull()
        ->and($row->email_key)->toBe(ConsentService::emailKey('new.address@example.com'))
        ->and($row->consent_text_id)->not->toBeNull();
});

it('clears everything of the buyer on anonymization and keeps the journal for the term (NF-122)', function (): void {
    marketingSettings();
    $customer = consenting(telegram: true);
    app(ConsentService::class)->revoke($customer, MarketingChannel::Telegram, MarketingConsentSource::Account);
    $message = queuedMessage($customer);

    app(CustomerAnonymizer::class)->anonymize($customer);
    $fresh = $customer->fresh();

    expect([$fresh->marketing_email_at, $fresh->marketing_telegram_at, $fresh->marketing_email_failures])->toBe([null, null, 0])
        ->and($message->fresh()->status)->toBe(MarketingMessageStatus::Cancelled)
        ->and(MarketingConsent::query()->count())->toBe(1);

    expect(app(MarketingRetention::class)->consents(microtime(true) + 10))->toBe(0);
    $this->travel(13)->months();
    expect(app(MarketingRetention::class)->consents(microtime(true) + 10))->toBe(1);
});

it('deletes the journal at once with a term of zero (NF-122)', function (): void {
    marketingSettings(['consent_log_keep_months' => 0]);
    $customer = Customer::factory()->create();
    app(ConsentService::class)->grant($customer, MarketingConsentSource::Account);

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(MarketingConsent::query()->count())->toBe(0);
});

it('places the request even when recording the consent fails (SB-04, R4)', function (): void {
    marketingSettings();
    sales(['stock_tracking' => true, 'min_order_amount' => 0]);
    resetFormGuard();
    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);
    $this->get(route('account'))->assertOk();
    $cart = cartWith(sellable(['stock_qty' => 5]));
    $cart->forceFill(['customer_id' => $customer->id])->save();
    $component = livewireWithCart(CheckoutForm::class, $cart);
    $this->travel(5)->seconds();
    // The journal cannot be written.
    DB::statement('DROP TABLE marketing_consents');

    fillCheckout($component)->set('marketingConsent', true)->call('submit')->assertHasNoErrors()->assertRedirect();

    expect(Order::query()->count())->toBe(1)->and($customer->fresh()->marketing_email_at)->toBeNull();
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL.');

it('keeps a forged tick of the registration out while consent is off (SB-04, R5)', function (): void {
    $this->post(route('customer.register.store'), registrationBody(['marketing' => '1']))->assertRedirect(route('customer.confirm'));

    $payload = CustomerVerificationCode::query()->latest('id')->firstOrFail()->payload;
    expect($payload)->not->toHaveKey('marketing')->not->toHaveKey('user_agent');

    marketingSettings();
    $this->post(route('customer.confirm.store'), ['code' => lastSentCode()]);
    expect(Customer::query()->where('email', 'ivan.test@example.com')->firstOrFail()->marketing_email_at)->toBeNull();
});

it('makes a new version when the consent page itself is edited (SB-08, R6)', function (): void {
    $page = Page::factory()->create(['content' => '<p>Один</p>']);
    $other = Page::factory()->create();
    marketingSettings(['consent_page_id' => $page->id]);
    $first = app(ConsentTexts::class)->currentId();

    $other->update(['content' => '<p>Другое</p>']);
    $page->update(['meta_title' => 'Заголовок']);
    expect(MarketingConsentText::query()->count())->toBe(1);

    $page->update(['content' => '<p>Два</p>']);

    expect(MarketingConsentText::query()->count())->toBe(2)
        ->and(app(ConsentTexts::class)->currentId())->not->toBe($first);
});

it('adds no query to a change of e-mail without consent (NF-115, R7)', function (): void {
    $customer = Customer::factory()->create();
    DB::enableQueryLog();

    app(ConsentService::class)->recordEmailChange($customer);

    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

it('offers the address check in the customer list to a manager while consent is on (SB-10, R13)', function (): void {
    $this->actingAs(User::factory()->manager()->create());
    Livewire::test(ListCustomers::class)->assertActionHidden('checkAddress');

    marketingSettings();
    Livewire::test(ListCustomers::class)->assertActionVisible('checkAddress')
        ->callAction('checkAddress', ['email' => 'nobody@example.test'])->assertNotified(__('consent.admin.nothing_found'));
});
