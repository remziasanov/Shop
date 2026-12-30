<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/telegram_staff.php';

use App\Enums\AuditAction;
use App\Enums\ExportType;
use App\Enums\MailingStatus;
use App\Enums\MailTemplateKey;
use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Enums\OrderStatus;
use App\Enums\PromoFailure;
use App\Enums\PromoType;
use App\Enums\ReturnState;
use App\Enums\SalesMode;
use App\Exceptions\MailingException;
use App\Exceptions\SegmentException;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Mailings\Pages\CreateMailing;
use App\Filament\Resources\Mailings\Pages\ViewMailing;
use App\Filament\Widgets\MarketingPauseWidget;
use App\Jobs\SendMailNotification;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\OrderPlacedCustomerMail;
use App\Models\AdminAuditEntry;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerStat;
use App\Models\Mailing;
use App\Models\MarketingConsent;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Page;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\PromoLink;
use App\Models\Role;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\ExportManager;
use App\Services\Marketing\ConsentAdmin;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\Mailings\MailingFigures;
use App\Services\Marketing\Mailings\MailingSaver;
use App\Services\Marketing\Mailings\MailingService;
use App\Services\Marketing\MarketingPause;
use App\Services\Marketing\UnsubscribeLinks;
use App\Services\Notifications\Templates\MailTemplateSaver;
use App\Services\Promo\PromoCartService;
use App\Services\Promo\PromoService;
use App\Services\Promo\PromoViewer;
use App\Services\Segments\SegmentService;
use App\Settings\LegalSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/*
 * Acceptance scenarios 43 and 44 of version 3.3 (TZ section 41). What needs a browser, real mail or a real Telegram is in
 * the manual check list of docs/PROGRESS.md.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo('2026-12-21 09:00:00');
});

/** The separate box of advertising letters: keeps what it accepts and refuses while `$refuse` is set. */
final class V33Transport extends AbstractTransport
{
    /** @var list<Email> */
    public array $sent = [];

    public bool $refuse = false;

    protected function doSend(SentMessage $message): void
    {
        if ($this->refuse) {
            throw new UnexpectedResponseException('Expected response code "250" but got code "451", with message "451 4.7.1 Rate limit exceeded".', 451);
        }

        /** @var Email $original */
        $original = $message->getOriginalMessage();
        $this->sent[] = $original;
    }

    public function __toString(): string
    {
        return 'v33://';
    }
}

function v33Transport(): V33Transport
{
    $transport = new V33Transport;
    Mail::extend('v33', fn (): V33Transport => $transport);
    config(['mail.mailers.marketing' => ['transport' => 'v33', 'host' => 'box.example.test']]);
    Mail::purge('marketing');

    return $transport;
}

/** @return list<Email> what went to the address */
function v33Mails(V33Transport $transport, string $email): array
{
    return array_values(array_filter($transport->sent, fn (Email $mail): bool => $mail->getTo()[0]->getAddress() === $email));
}

function v33Register(string $email, array $extra = []): Customer
{
    test()->post(route('customer.register.store'), registrationBody(['email' => $email] + $extra))->assertRedirect(route('customer.confirm'));
    test()->post(route('customer.confirm.store'), ['code' => lastSentCode()]);
    $customer = Customer::query()->where('email', $email)->firstOrFail();
    v33NewVisitor();

    return $customer;
}

/** The next request comes from someone else: no session, no remembered guard or viewer. */
function v33NewVisitor(): void
{
    test()->flushSession();
    nextRequest();
    app()->forgetScopedInstances();
}

/** A cart of a customer (null: of a guest), left alone from now on. */
function v33Cart(?Customer $customer, Product ...$products): Cart
{
    $cart = cartWith(...$products);

    if ($customer !== null) {
        $cart->forceFill(['customer_id' => $customer->id])->save();
    }

    return $cart->fresh();
}

function v33Message(Customer $customer, MarketingMessageKind $kind): ?MarketingMessage
{
    return MarketingMessage::query()->where('customer_id', $customer->id)->where('kind', $kind->value)->latest('id')->first();
}

it('runs scenario 43: she agreed, forgot the cart and unsubscribed in one press', function (): void {
    sales(['stock_tracking' => true, 'min_order_amount' => 0]);
    resetFormGuard();
    $legal = app(LegalSettings::class);
    $legal->seller_details = 'ИП Тестов, ИНН 000000000000';
    $legal->save();
    $real = app('mail.manager');
    $admin = User::factory()->admin()->create();
    $shirt = sellable(['name' => 'Футболка <b>[x](https://evil.example)', 'base_price' => '900.00', 'final_price' => '900.00', 'stock_qty' => 10]);
    $mug = sellable(['name' => 'Кружка', 'base_price' => '300.00', 'final_price' => '300.00', 'stock_qty' => 5]);
    $jacket = sellable(['name' => 'Куртка', 'base_price' => '5000.00', 'final_price' => '5000.00']);

    // Right after the update nothing of the stage shows and nothing is read or written.
    Mail::fake();
    $this->get(route('customer.register'))->assertOk()->assertDontSee('data-marketing-consent', false);
    livewireWithCart(CheckoutForm::class, v33Cart(null, $mug))->assertDontSee('data-marketing-consent', false);
    $this->actingAs($admin);

    foreach (['/admin/segments', '/admin/mailings', '/admin/marketing-messages'] as $url) {
        expect($this->get($url)->status())->toBeIn([403, 404], $url);
    }

    DB::enableQueryLog();

    foreach (['shop:mailings', 'shop:reengage', 'shop:segments'] as $command) {
        Artisan::call($command);
    }

    expect(array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('/\b(carts|orders|customers|marketing_messages|mailings|customer_segments)\b/', $q['query']) === 1))->toBe([])
        ->and(MarketingMessage::query()->count())->toBe(0);
    DB::disableQueryLog();

    // The administrator turns consent and the cart reminder on.
    $page = Page::factory()->create(['slug' => 'soglasie', 'is_active' => true]);
    marketingSettings([
        'consent_page_id' => $page->id, 'mailings_enabled' => false, 'abandoned_cart_enabled' => true, 'abandoned_cart_delay_hours' => 3,
        'abandoned_cart_email' => true, 'abandoned_cart_telegram' => false, 'abandoned_cart_promo_enabled' => false, 'customer_interval_days' => 3,
    ]);
    v33NewVisitor();
    $this->get(route('customer.register'))->assertSee('data-marketing-consent', false)->assertDontSee('name="marketing" value="1" checked', false);

    // A guest is never offered the box.
    livewireWithCart(CheckoutForm::class, v33Cart(null, $jacket))->assertDontSee('data-marketing-consent', false);
    $anna = v33Register('anna@example.com', ['marketing' => '1']);
    $boris = v33Register('boris@example.com');
    $journal = MarketingConsent::query()->where('customer_id', $anna->id)->get();

    expect($journal)->toHaveCount(2)
        ->and($journal->pluck('source')->unique()->all())->toBe([MarketingConsentSource::Registration])
        ->and($journal->every(fn (MarketingConsent $row): bool => $row->consent_text_id !== null && $row->ip === '127.0.0.1'))->toBeTrue()
        ->and(MarketingConsent::query()->where('customer_id', $boris->id)->count())->toBe(0);

    // From here on letters really go: the advertising ones to their own box.
    Mail::swap($real);
    $transport = v33Transport();
    expect(fn () => $boris->fill(['marketing_email_at' => now()]))->toThrow(MassAssignmentException::class);
    expect($boris->fresh()->marketing_email_at)->toBeNull();
    $this->actingAs($admin);
    Livewire::test(ViewCustomer::class, ['record' => $boris->getRouteKey()])->assertActionDoesNotExist('grant_consent');

    // Carts are left at 17:00; the guest keeps one with a jacket.
    $this->travelTo('2026-12-21 17:00:00');
    $annaCart = v33Cart($anna, $shirt, $mug);
    v33Cart($boris, $shirt, $mug);
    v33Cart(null, $jacket);
    $this->travelTo('2026-12-21 21:00:00');
    Artisan::call('shop:reengage');
    Artisan::call('shop:reengage');

    expect(MarketingMessage::query()->count())->toBe(1)->and(v33Message($anna, MarketingMessageKind::AbandonedCart))->not->toBeNull();

    Artisan::call('shop:mailings');
    expect($transport->sent)->toBe([]);

    // Overnight the mugs run out.
    $mug->forceFill(['stock_qty' => 0])->save();
    $this->travelTo('2026-12-22 10:03:00');
    Artisan::call('shop:mailings');
    $mail = v33Mails($transport, $anna->email)[0] ?? null;
    expect($mail)->not->toBeNull();
    $html = (string) $mail->getHtmlBody();

    expect($html)->toContain('900')->toContain(__('mail_templates.cart.button'))->toContain('ИП Тестов')->toContain(__('marketing_mail.unsubscribe'))
        ->toContain('&lt;b&gt;')->not->toContain('<b>[x]')->not->toContain('href="https://evil.example')->not->toContain('Кружка')
        ->and($mail->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toContain('/unsubscribe/'.$anna->uuid)
        ->and($mail->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString())->toBe('List-Unsubscribe=One-Click')
        ->and(v33Mails($transport, $boris->email))->toBe([]);

    // No second reminder, however long she stays away; a new position does not bring one before 14 days.
    foreach ([1, 7] as $days) {
        $this->travelTo(now()->addDays($days));
        Artisan::call('shop:reengage');
    }

    CartItem::factory()->forProduct($jacket)->create(['cart_id' => $annaCart->id]);
    DB::table('carts')->where('id', $annaCart->id)->update(['updated_at' => now()]);
    $this->travelTo(now()->addHours(5));
    Artisan::call('shop:reengage');
    expect(MarketingMessage::query()->where('customer_id', $anna->id)->count())->toBe(1);

    // A chain letter waits in the queue when she unsubscribes.
    marketingSettings(['chains_enabled' => true, 'chain_winback_enabled' => true, 'mailings_enabled' => false]);
    $waiting = queuedMessage($anna, extra: ['kind' => MarketingMessageKind::ChainWinback, 'priority' => 1]);
    preg_match('~<(.+)>~', (string) $mail->getHeaders()->get('List-Unsubscribe')?->getBodyAsString(), $match);
    $url = html_entity_decode($match[1]);
    v33NewVisitor();
    $this->get($url)->assertOk()->assertSee('method="post"', false);
    expect($anna->fresh()->marketing_email_at)->not->toBeNull();
    $this->get($url.'x')->assertNotFound();
    $this->post($url)->assertOk()->assertSee(__('consent.unsubscribe.done'));

    $revoked = MarketingConsent::query()->where('customer_id', $anna->id)->where('action', MarketingConsentAction::Revoked->value)->sole();
    expect($revoked->source)->toBe(MarketingConsentSource::UnsubscribeLink)
        ->and($revoked->marketing_message_id)->toBe(v33Message($anna, MarketingMessageKind::AbandonedCart)->id)
        ->and($anna->fresh()->marketing_telegram_at)->not->toBeNull();

    $this->travelTo(now()->addDay()->setTime(11, 0));
    DB::table('marketing_messages')->where('id', $waiting->id)->update(['created_at' => now()]);
    Artisan::call('shop:mailings');
    expect($waiting->fresh()->status)->toBe(MarketingMessageStatus::Skipped)->and($waiting->fresh()->skip_reason)->toBe(MarketingSkipReason::NoConsent);
    $order = Order::factory()->create(['customer_email' => $anna->email, 'customer_id' => $anna->id]);
    SendMailNotification::dispatch($order->id, SendMailNotification::CUSTOMER_PLACED);
    expect(app('mailer')->getSymfonyTransport()->messages()->map(fn (SentMessage $m): string => $m->getOriginalMessage()->getTo()[0]->getAddress())->all())
        ->toContain($anna->email);

    // A promo code: Viktor gets a personal one, Boris cannot use it, the next reminder has none.
    marketingSettings(['chains_enabled' => false, 'mailings_enabled' => false, 'abandoned_cart_promo_enabled' => true, 'abandoned_cart_promo_type' => 'percent',
        'abandoned_cart_promo_value' => '10', 'abandoned_cart_promo_days' => 7, 'customer_interval_days' => 0]);
    $viktor = consenting(email: false, attributes: ['email' => 'viktor@example.com']);
    app(ConsentService::class)->grant($viktor, MarketingConsentSource::Account, [MarketingChannel::Email]);
    $viktor = $viktor->fresh();
    $viktorCart = v33Cart($viktor, $shirt);
    $this->travelTo(now()->addHours(4));
    Artisan::call('shop:reengage');
    Artisan::call('shop:mailings');
    $code = PromoCode::query()->where('customer_id', $viktor->id)->sole();
    expect($code->code)->toStartWith('CART-')->and($viktorCart->fresh()->promo_code)->toBe($code->code)
        ->and((string) v33Mails($transport, $viktor->email)[0]->getHtmlBody())->toContain($code->code)
        ->and(app(PromoService::class)->evaluate([], $code->code, new PromoViewer($boris->customer_group_id, $boris->id, true))->failure)->not->toBeNull();

    $this->travelTo(now()->addMonth()->setTime(11, 0));
    DB::table('carts')->where('id', $viktorCart->id)->update(['updated_at' => now()->subHours(4)]);
    Artisan::call('shop:reengage');
    Artisan::call('shop:mailings');
    $mails = v33Mails($transport, $viktor->email);
    expect($mails)->toHaveCount(2)->and((string) $mails[1]->getHtmlBody())->not->toContain('CART-');

    // Anonymization keeps only the journal of consent.
    app(CustomerAnonymizer::class)->anonymize($viktor->fresh());
    expect($viktor->fresh()->marketing_email_at)->toBeNull()->and($code->fresh()->is_active)->toBeFalse()
        ->and(CustomerStat::query()->where('customer_id', $viktor->id)->exists())->toBeFalse()
        ->and(DB::table('customer_segment_members')->where('customer_id', $viktor->id)->exists())->toBeFalse()
        ->and(app(ConsentAdmin::class)->lookup($admin, 'viktor@example.com'))->not->toBeEmpty();
});

it('runs scenario 44: a mailing to a segment within the limit of the mail server', function (): void {
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    resetFormGuard();
    $transport = v33Transport();
    $admin = User::factory()->admin()->create(['email' => 'owner@example.test']);
    $manager = User::factory()->create(['email' => 'manager@example.test']);
    $manager->forceFill(['role_id' => Role::query()->where('code', 'manager')->value('id')])->save();
    marketingSettings([
        'segments_enabled' => true, 'mailings_enabled' => true, 'email_per_hour' => 12, 'email_per_day' => 200, 'customer_interval_days' => 0,
        'mailing_min_interval_days' => 7,
    ]);

    $coffee = Category::factory()->create(['name' => 'Кофе']);
    $beans = Category::factory()->create(['name' => 'Зерно', 'parent_id' => $coffee->id]);
    $arabica = Product::factory()->inCategory($beans)->create(['name' => 'Арабика', 'base_price' => '1000.00', 'final_price' => '1000.00', 'sales_mode' => SalesMode::Both, 'stock_qty' => 10]);
    $robusta = Product::factory()->inCategory($coffee)->create(['name' => 'Робуста', 'base_price' => '700.00', 'final_price' => '700.00', 'sales_mode' => SalesMode::Both, 'stock_qty' => 10]);
    $bought = function (Customer $customer, ReturnState $returns = ReturnState::None) use ($arabica): void {
        $order = Order::factory()->create(['customer_id' => $customer->id, 'customer_email' => $customer->email, 'status' => OrderStatus::Completed]);
        $order->forceFill(['completed_at' => now()->subDays(45), 'return_state' => $returns, 'total' => '1000.00'])->save();
        OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $arabica->id]);
    };
    $members = [];

    foreach (range(1, 40) as $i) {
        // 31 of 40 agreed to letters.
        $customer = $i <= 31 ? consenting() : consenting(email: false);
        $bought($customer);
        $members[] = $customer;
    }

    $returned = consenting();
    $bought($returned, ReturnState::Full);
    $blocked = consenting(attributes: ['is_blocked' => true]);
    $bought($blocked);
    $outsider = consenting();

    $segments = app(SegmentService::class);
    $segments->recalculateStats($admin);
    expect($segments->addPresets($admin))->toBe(6);
    $segment = $segments->save($admin, null, ['name' => 'Кофеманы', 'conditions' => [
        ['type' => 'bought_category', 'category_ids' => [$coffee->id]],
        ['type' => 'last_order', 'mode' => 'before', 'days' => 30],
    ]]);
    expect($segment->fresh()->members_count)->toBe(40);

    $promo = PromoCode::factory()->create(['code' => 'COFFEE15', 'type' => PromoType::Percent, 'value' => '15.00', 'is_active' => true]);
    $promo->forceFill(['segment_id' => $segment->id])->save();
    $group = CustomerGroup::retail()->id;
    $evaluate = fn (?Customer $customer) => app(PromoService::class)->evaluate([], 'COFFEE15', new PromoViewer($group, $customer?->id, $customer !== null));
    // With an empty cart a member fails only for the lack of goods; the others are refused by the restriction.
    expect($evaluate($members[0])->failure)->toBe(PromoFailure::NoEligibleItems)
        ->and($evaluate($outsider)->failure)->toBe(PromoFailure::GroupNotAllowed)
        ->and($evaluate(null)->failure)->toBeIn([PromoFailure::GroupNotAllowed, PromoFailure::OnlyRegistered])
        ->and(fn () => $segments->delete($admin, $segment))->toThrow(SegmentException::class);

    // With coffee in the cart the member gets the discount, the others are refused.
    $lines = app(PromoCartService::class)->lines(app(CartService::class)->summary(cartWith($arabica)));
    $apply = fn (?Customer $customer) => app(PromoService::class)->evaluate($lines, 'COFFEE15', new PromoViewer($group, $customer?->id, $customer !== null));
    expect($apply($members[0])->failure)->toBeNull()
        ->and($apply($members[0])->discount)->toBe(15000)
        ->and($apply($outsider)->failure)->toBe(PromoFailure::GroupNotAllowed)
        ->and($apply($outsider)->discount)->toBe(0)
        ->and($apply(null)->discount)->toBe(0);

    // The manager writes the draft and tests it, but cannot start.
    $this->actingAs($manager);
    $form = [
        'name' => 'Кофе недели', 'code' => 'coffee', 'channels' => ['email'], 'audience' => 'segment', 'segment_id' => $segment->id,
        'subject' => 'Кофе недели', 'body' => 'Привет, {name}! Ваш код {promo_code}.', 'product_ids' => [$arabica->id, $robusta->id],
        'button_text' => 'Выбрать', 'button_url' => '/catalog', 'promo_mode' => 'shared', 'promo_code_id' => $promo->id, 'exclude_recent_days' => 7,
    ];

    foreach ([['body' => '{password}'], ['body' => '[x](https://evil.example)'], ['body' => '[x](javascript:alert(1))']] as $bad) {
        expect(fn () => app(MailingSaver::class)->save($manager, null, $bad + $form))->toThrow(ValidationException::class);
    }

    Livewire::test(CreateMailing::class)
        ->fillForm(['body' => "<script>alert(1)</script>\n\n{{ config('app.key') }}"] + $form)
        ->mountAction('preview')
        ->assertMountedActionModalSee('&amp;lt;script&amp;gt;', false)
        ->assertMountedActionModalDontSee((string) config('app.key'));

    $mailing = app(MailingSaver::class)->save($manager, null, $form);
    Livewire::test(ViewMailing::class, ['record' => $mailing->id])->assertActionHidden('start')->callAction('test')->assertNotified(__('mailings.notifications.test_sent'));
    expect(v33Mails($transport, $manager->email))->toHaveCount(1)
        ->and(fn () => app(MailingService::class)->start($manager, $mailing->fresh(), true))->toThrow(AuthorizationException::class);
    // A direct request of the page: the hidden action is not mounted, so nothing starts.
    Livewire::test(ViewMailing::class, ['record' => $mailing->id])
        ->call('mountAction', 'start')->set('mountedActions.0.data.tested', true)->call('callMountedAction');
    expect($mailing->fresh()->status)->toBe(MailingStatus::Draft)->and(MarketingMessage::query()->count())->toBe(0);

    // The administrator sees the numbers, ticks the box and starts.
    $this->actingAs($admin);
    $this->travelTo('2026-12-21 10:00:00');
    Livewire::test(ViewMailing::class, ['record' => $mailing->id])
        ->mountAction('start')
        ->assertMountedActionModalSee(__('mailings.start.recipients', ['count' => 31, 'audience' => 40, 'without' => 9]))
        ->assertMountedActionModalSee(__('mailings.start.estimate', ['hour' => 12, 'day' => 200, 'time' => __('mailings.estimate.hours', ['count' => 3])]))
        ->setActionData(['tested' => true])->callMountedAction()->assertHasNoActionErrors();

    $mailing->refresh();
    expect($mailing->status)->toBe(MailingStatus::Sending)->and($mailing->recipients_count)->toBe(31)
        ->and(PromoLink::query()->where('mailing_id', $mailing->id)->where('slug', 'like', 'm'.$mailing->id.'-%')->count())->toBe(3);

    $sent = fn (): int => MarketingMessage::query()->where('mailing_id', $mailing->id)->where('status', 'sent')->count();
    $run = function (int $minutes = 5): void {
        $this->travelTo(now()->addMinutes($minutes));
        Artisan::call('shop:mailings');
    };
    $run(3);
    expect($sent())->toBe(1);

    foreach (range(1, 11) as $i) {
        $run();
    }

    // Two commands at once within the limit: tests/Feature/Marketing/SendingTest.php (ML-12, MySQL).
    Artisan::call('shop:mailings');
    expect($sent())->toBe(12);

    // One refuses by the button of the mail service, another is blocked: neither letter goes.
    $queued = MarketingMessage::query()->where('mailing_id', $mailing->id)->where('status', 'queued')->orderBy('id')->get();
    $leaver = Customer::query()->findOrFail($queued[0]->customer_id);
    $banned = Customer::query()->findOrFail($queued[1]->customer_id);
    v33NewVisitor();
    $this->post(UnsubscribeLinks::email($leaver, $queued[0]->id), ['List-Unsubscribe' => 'One-Click'])->assertOk();
    $banned->forceFill(['is_blocked' => true])->save();

    // A typo: pause, no more letters, no editing; resume.
    app(MailingService::class)->pause($admin, $mailing);
    $run(60);
    expect($sent())->toBe(12)
        ->and(fn () => app(MailingSaver::class)->save($admin, $mailing->fresh(), $form))->toThrow(MailingException::class);
    app(MailingService::class)->resume($admin, $mailing);
    $run();

    // The server answers with a limit: advertising stops for an hour, the order letter of another customer goes.
    $transport->refuse = true;

    foreach (range(1, 5) as $i) {
        $run();
    }

    expect(app(MarketingPause::class)->emailPausedUntil())->not->toBeNull();
    // The warning of the settings page and of the dashboard.
    $this->actingAs($admin);
    expect(MarketingPauseWidget::canView())->toBeTrue();
    Livewire::test(MarketingPauseWidget::class)->assertSee(__('reengagement.pause.widget'));
    Livewire::test(ManageReengagementSettings::class)->assertSee(__('reengagement.pause.title', ['time' => app(MarketingPause::class)->emailPausedUntil()->format('d.m.Y H:i')]));
    $order = Order::factory()->create(['customer_email' => 'other@example.test']);
    SendMailNotification::dispatch($order->id, SendMailNotification::CUSTOMER_PLACED);
    expect(app('mailer')->getSymfonyTransport()->messages()->map(fn (SentMessage $m): string => $m->getOriginalMessage()->getTo()[0]->getAddress())->all())
        ->toContain('other@example.test');
    $transport->refuse = false;

    for ($i = 0; $i < 60 && $mailing->fresh()->status !== MailingStatus::Sent; $i++) {
        $run();
    }

    // Five visits from four browsers and an order by the link with the code.
    $link = PromoLink::query()->where('mailing_id', $mailing->id)->orderBy('id')->firstOrFail();
    v33NewVisitor();
    $agent = ['User-Agent' => 'Mozilla/5.0'];
    $first = $this->get('/go/'.$link->slug, $agent);
    $this->withCookie('shop_pl_seen', (string) $first->getCookie('shop_pl_seen')?->getValue())->get('/go/'.$link->slug, $agent);
    $this->defaultCookies = [];

    foreach (range(1, 3) as $i) {
        $this->get('/go/'.$link->slug, $agent);
    }

    $buyer = Customer::query()->findOrFail(MarketingMessage::query()->where('mailing_id', $mailing->id)->where('status', 'sent')->value('customer_id'));
    $cart = v33Cart($buyer, $robusta);
    $cart->forceFill(['promo_code' => 'COFFEE15', 'promo_applied_manually' => true])->save();
    v33NewVisitor();
    signInCustomer($this, $buyer);
    $this->get(route('account'))->assertOk();
    Livewire::withCookie('shop_pl', (string) $link->id);
    $checkout = livewireWithCart(CheckoutForm::class, $cart);
    $this->travel(5)->seconds();
    fillCheckout($checkout, overrides: ['email' => $buyer->email])->call('submit')->assertHasNoErrors();
    $order = Order::query()->latest('id')->firstOrFail();
    expect($order->customer_id)->toBe($buyer->id);
    expect($order->promo_link_id)->toBe($link->id)->and($order->promo_code)->toBe('COFFEE15');

    $mailing->refresh();
    $figures = app(MailingFigures::class)->for($mailing);
    $rows = MarketingMessage::query()->where('mailing_id', $mailing->id);
    expect($mailing->status)->toBe(MailingStatus::Sent)
        ->and($figures['statuses']['sent'])->toBe((clone $rows)->where('status', 'sent')->count())->toBe(29)
        ->and($figures['statuses']['skipped'])->toBe(2)
        ->and($figures['reasons'])->toEqual(['blocked' => 1, 'no_consent' => 1])
        ->and($figures['unsubscribed'])->toBe(1)
        ->and([$figures['clicks'], $figures['unique_clicks']])->toBe([5, 4])
        ->and($figures['orders_link'])->toBe(1)
        ->and($figures['orders_link_sum'])->toBe((int) round((float) $order->total * 100))
        ->and($figures['codes_used'])->toBe(1);

    // The next day a new mailing leaves those who already got one.
    v33NewVisitor();
    $this->actingAs($admin);
    $this->travelTo(now()->addDay()->setTime(11, 0));
    $next = app(MailingSaver::class)->save($admin, null, ['code' => 'coffee-next', 'promo_mode' => 'none', 'body' => 'Снова мы'] + $form);
    Livewire::test(ViewMailing::class, ['record' => $next->id])->mountAction('start')
        ->assertMountedActionModalSee(__('mailings.start.recent', ['count' => 29]));

    // Export: the journal has numbers only; a manager has no button.
    expect(app(ExportManager::class)->mayExportSegment($manager))->toBeFalse();
    app(ExportManager::class)->request(ExportType::SegmentCustomers, ['segment_id' => $segment->id], $admin);
    $entry = AdminAuditEntry::query()->where('action', AuditAction::SegmentExported->value)->sole();
    // 40 members, one of them blocked since the build.
    expect(json_encode($entry->data, JSON_UNESCAPED_UNICODE))->toContain('39')->not->toContain('@');

    // The editor of letters.
    marketingSettings(['mail_templates_enabled' => true]);
    $plain = Order::factory()->create(['customer_name' => '*Иван* {total}', 'customer_email' => 'ivan@example.test', 'total' => '1234.00']);
    $standard = (new OrderPlacedCustomerMail($plain))->render();
    app(MailTemplateSaver::class)->save($admin, MailTemplateKey::OrderPlaced, ['subject' => 'Заказ {order_number} принят', 'intro' => 'Спасибо, {customer_name}!']);
    $custom = new OrderPlacedCustomerMail($plain);
    expect($custom->envelope()->subject)->toBe('Заказ '.$plain->number.' принят')
        ->and($custom->render())->toContain('*Иван* {total}')->toContain('Спасибо');
    app(MailTemplateSaver::class)->reset($admin, MailTemplateKey::OrderPlaced);
    expect((new OrderPlacedCustomerMail($plain))->render())->toBe($standard);

    // Switching off hides the resource, and then all advertising stops; old refusal links still open.
    marketingSettings(['mailings_enabled' => false]);
    $this->actingAs($admin)->get('/admin/mailings')->assertNotFound();
    marketingSettings(['consent_enabled' => false, 'mailings_enabled' => true]);
    $waiting = queuedMessage($members[0], extra: ['mailing_id' => $next->id]);
    $before = count($transport->sent);
    Artisan::call('shop:mailings');
    expect(count($transport->sent))->toBe($before)->and($waiting->fresh()->status)->toBe(MarketingMessageStatus::Queued);
    v33NewVisitor();
    $this->get(UnsubscribeLinks::email($members[0]))->assertOk();
});
