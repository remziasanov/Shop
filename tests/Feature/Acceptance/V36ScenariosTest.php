<?php

declare(strict_types=1);

use App\Enums\GiftCertificateStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Exceptions\CartChangedException;
use App\Exceptions\CertificateException;
use App\Exceptions\ReturnException;
use App\Jobs\SendCertificateReminder;
use App\Jobs\SendGiftCertificate;
use App\Mail\CustomerCodeMail;
use App\Mail\GiftCertificateMail;
use App\Models\Customer;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Models\User;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificatePayments;
use App\Services\Certificates\CertificateService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\CustomerAuthService;
use App\Services\Loyalty\ReferralAttribution;
use App\Services\Loyalty\ReferralModeration;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentSummary;
use App\Services\Promo\PromoAttemptGuard;
use App\Services\Reports\CertificateLiabilities;
use App\Services\Reports\LoyaltyLiabilities;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use App\Services\Returns\ReturnService;
use App\Settings\LoyaltySettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/order_edit.php';
require_once __DIR__.'/../../Support/payments.php';

/**
 * Acceptance scenarios 49 (certificate) and the «Приведи друга» part of 50 (NF-158); the points part of 50 is in
 * V36PointsScenarioTest, the parallel checkouts in the MySQL tests of certificates and points.
 */
beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    returnsOn();
});

it('runs scenario 49: issue, pay, edit, return, expire and erase a certificate', function (): void {
    Queue::fake();
    payments();
    // Before anything is switched on: no page and no field.
    $this->get('/gift-card')->assertNotFound();
    certificatesOn();
    $admin = returnAdmin();
    $manager = User::factory()->manager()->create();
    $service = app(CertificateService::class);

    // Issue with a letter; the code is nowhere in clear.
    $certificate = issueCertificate(['amount' => 300000, 'reason' => 'Розыгрыш к Новому году', 'recipientName' => 'Анна', 'recipientEmail' => 'anna@example.com'], $admin);
    $code = certificateCode($certificate);
    $service->send($admin, $certificate->refresh(), justIssued: true);
    Queue::assertPushed(SendGiftCertificate::class, 1);
    app()->call([new SendGiftCertificate($certificate->id), 'handle']);
    Mail::assertSent(GiftCertificateMail::class, fn (GiftCertificateMail $mail): bool => $mail->hasTo('anna@example.com') && count($mail->attachments()) === 1);
    expect((string) $certificate->transactions()->sole()->amount)->toBe('3000.00')
        ->and($certificate->refresh()->maskedCode())->toBe('••••'.substr($code, -4));

    // Three wrong codes of a guest pause the certificate field, not the promo field.
    foreach (range(1, 3) as $attempt) {
        expect($service->findGuarded('AAAA-AAAA-AAAA-AAAA', null, '203.0.113.5', 'guest')->error)->toBe(__('certificates.messages.not_found'));
    }

    expect($service->findGuarded($code, null, '203.0.113.5', 'guest')->wait)->toBeGreaterThan(0)
        ->and(app(PromoAttemptGuard::class)->attempt('203.0.113.5', 'guest'))->toBe(0);
    $this->travel(61)->seconds();
    expect($certificate->number)->toBe('ПС-000001')->and($certificate->status)->toBe(GiftCertificateStatus::Active)
        ->and(json_encode([DB::table('gift_certificates')->get(), DB::table('gift_certificate_transactions')->get(), DB::table('admin_audit_log')->get()], JSON_UNESCAPED_UNICODE))
        ->not->toContain($code)->not->toContain(app(CertificateCode::class)->format($code));
    expect(fn () => issueCertificate([], $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->reveal($manager, $certificate->refresh(), 'screen'))->toThrow(AuthorizationException::class)
        ->and(fn () => issueCertificate(['amount' => 6000000], $admin))->toThrow(CertificateException::class);

    // Checkout: 2 300 ₽ of goods and 300 ₽ delivery.
    $cup = sellable(['name' => 'Чашка', 'base_price' => '600.00']);
    $kettle = sellable(['name' => 'Чайник', 'base_price' => '1200.00']);
    $tea = sellable(['name' => 'Чай', 'base_price' => '500.00']);
    $cart = cartWith($cup, $kettle, $tea);
    $cart->forceFill(['gift_certificate_id' => $certificate->id])->save();
    $data = new CheckoutData(...array_merge(get_object_vars(checkoutData('samovyvoz')), [
        'deliveryKey' => courierKey(), 'address' => 'г. Тестоград, ул. Примерная, 1', 'shownCertificate' => 260000,
    ]));
    // The balance changes in another tab: nothing is created.
    $service->adjust($admin, $certificate->refresh(), -50000, 'Проверка', $certificate->version);
    expect(fn () => app(OrderService::class)->createFromCart($cart, $data))->toThrow(CartChangedException::class)
        ->and(Order::query()->count())->toBe(0);
    $service->adjust($admin, $certificate->refresh(), 50000, 'Проверка', $certificate->version);
    $order = app(OrderService::class)->createFromCart($cart->refresh(), $data);

    expect($order->total)->toBe('2600.00')->and($order->certificate_amount)->toBe('2600.00')->and($order->payment_status)->toBe(PaymentStatus::Paid)
        ->and($certificate->refresh()->balance)->toBe('400.00');
    $this->get(route('order.thanks', $order->uuid))->assertOk()->assertSee($certificate->maskedCode());
    // The revenue of the day keeps the goods; what a certificate paid is shown apart.
    app(SalesReportBuilder::class)->recalculate($order->created_at->format('Y-m-d'));
    $totals = app(SalesReportQuery::class)->totals(ReportPeriod::make('today', null, null));
    expect($totals['certificate'])->toBe(260000)->and($totals['revenue'])->toBe($totals['goods'] + $totals['delivery']);

    // The editor: without the cup, then a plaid without a top-up.
    $editor = app(OrderEditor::class);
    $item = fn (string $name): int => (int) $order->items->firstWhere('name', $name)->product_id;
    $without = editData($order)->with(['items' => array_values(array_filter(editData($order)->items, fn ($line): bool => $line->productId !== $item('Чашка')))]);
    $order = $editor->apply($order->id, (int) $order->version, $without, $admin)->order;
    expect($order->total)->toBe('2000.00')->and($certificate->refresh()->balance)->toBe('1000.00');

    $plaid = sellable(['name' => 'Плед', 'base_price' => '1000.00']);
    $order = $editor->apply($order->id, (int) $order->version, addItem(editData($order), $plaid, 1), $admin)->order;
    expect($order->total)->toBe('3000.00')->and($order->certificate_amount)->toBe('2000.00')->and($order->payment_status)->toBe(PaymentStatus::Partial)
        ->and($certificate->refresh()->balance)->toBe('1000.00');
    pay($order, 1000);
    $order = completeOrder($order->refresh(), $admin);

    // Return the kettle: 800 ₽ to the certificate, 400 ₽ in money.
    $index = $order->items->values()->search(fn ($line): bool => $line->name === 'Чайник');
    $return = draftReturn($order, [$index => 1], [], $admin);
    $post = fn (?int $part) => app(ReturnService::class)->post($return->id, $order->refresh()->version, $return->refresh()->version, $admin, certificatePart: $part);
    expect(fn () => $post(10000))->toThrow(ReturnException::class);
    $posted = $post(null);
    $order->refresh();
    expect($posted->certificate_refund)->toBe('800.00')->and($certificate->refresh()->balance)->toBe('1800.00')
        ->and($order->certificate_amount)->toBe('1200.00')->and($order->returned_amount)->toBe('1200.00')
        // Paid 1 000 in money of 1 800 owed after the return: 400 go back to the buyer.
        ->and(PaymentSummary::of($order)->overpaid())->toBe(40000);

    // Another order paid by staff empties it.
    $second = paidOrder('2500.00');
    $payments = app(CertificatePayments::class);
    $quote = $payments->lookup($manager, $second, $code, '127.0.0.1');
    $second = $payments->redeemByStaff($second->id, (int) $second->version, $quote->certificate->id, $quote->amount, $manager);
    expect($second->certificate_amount)->toBe('1800.00')->and($certificate->refresh()->status)->toBe(GiftCertificateStatus::Used);
    expect(fn () => app(ReturnService::class)->cancel($posted->id, 'Ошибка', $posted->refresh()->version, $admin))->toThrow(ReturnException::class);

    app(OrderService::class)->changeStatus($second, OrderStatus::Cancelled, $admin);
    expect($certificate->refresh()->balance)->toBe('1800.00')->and($certificate->status)->toBe(GiftCertificateStatus::Active);

    // The reminder 14 days before the term, once.
    $this->travelTo($certificate->expires_at->copy()->subDays(10)->setTime(11, 0));
    $this->artisan('shop:loyalty')->assertSuccessful();
    Queue::assertPushed(SendCertificateReminder::class, 1);

    // Expiry and prolongation.
    $this->travel(11)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect($certificate->refresh()->status)->toBe(GiftCertificateStatus::Expired)->and($certificate->balance)->toBe('0.00')
        ->and($service->findGuarded($code, null, '203.0.113.6', 'later')->error)->toContain('истёк');
    $service->extend($admin, $certificate, now()->addDays(90), $certificate->version);
    expect($certificate->refresh()->status)->toBe(GiftCertificateStatus::Active)->and($certificate->balance)->toBe('1800.00');

    $liabilities = app(CertificateLiabilities::class)->for(ReportPeriod::make('custom', '2000-01-01', now()->format('Y-m-d')));
    expect($liabilities['outstanding']['amount'])->toBe(180000);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();
    $anna = Customer::factory()->create(['email' => 'anna@example.com']);
    app(CustomerAnonymizer::class)->anonymize($anna);
    $certificate->refresh();
    expect($certificate->recipient_name)->toBeNull()->and($certificate->recipient_email)->toBeNull()
        ->and($certificate->status)->toBe(GiftCertificateStatus::Active);
});

it('runs the «Приведи друга» part of scenario 50', function (): void {
    referralOn();
    $admin = returnAdmin();
    $manager = User::factory()->manager()->create();
    $anna = verifiedCustomer(['referral_code' => 'ABCDEFGH', 'phone' => '+79051234567']);
    verifiedCustomer(['referral_code' => 'HGFEDCBA']);

    // Her own link gives her no mark.
    signInCustomer($this, $anna);
    expect($this->get('/r/ABCDEFGH')->getCookie(ReferralAttribution::COOKIE))->toBeNull();
    $this->flushSession();
    nextRequest();
    app('cookie')->flushQueuedCookies();

    // Boris opens her link, then somebody else's: he stays hers.
    $mark = $this->get('/r/ABCDEFGH')->getCookie(ReferralAttribution::COOKIE)->getValue();
    app('cookie')->flushQueuedCookies();
    $this->withCookie(ReferralAttribution::COOKIE, $mark)->get('/r/HGFEDCBA');

    $register = function (string $email, string $phone, string $ip) use ($mark): Customer {
        app('cookie')->flushQueuedCookies();
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->withCookie(ReferralAttribution::COOKIE, $mark)
            ->post(route('customer.register.store'), registrationBody(['email' => $email, 'phone' => $phone]))->assertRedirect(route('customer.confirm'));
        $code = Mail::queued(CustomerCodeMail::class)->last()->code;
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->withCookie(ReferralAttribution::COOKIE, $mark)
            ->post(route('customer.confirm.store'), ['email' => $email, 'code' => $code])->assertRedirect();
        $customer = Customer::query()->where('email', $email)->firstOrFail();
        $this->flushSession();
        nextRequest();

        return $customer;
    };
    $referral = fn (Customer $friend): LoyaltyReferral => LoyaltyReferral::query()->where('friend_id', $friend->id)->firstOrFail();

    $boris = $register('boris@example.com', '+7 905 765-43-21', '198.51.100.20');
    expect($referral($boris)->referrer_id)->toBe($anna->id);
    app(CustomerAuthService::class)->markPhoneVerified($boris);
    friendOrder($boris->refresh(), '1500.00', ['ip' => '198.51.100.20']);
    expect($referral($boris)->status)->toBe(ReferralStatus::Qualified)->and(pointsAccount($anna)->pending)->toBe(300);
    $this->travel(15)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect($referral($boris)->status)->toBe(ReferralStatus::Rewarded)->and(pointsAccount($anna)->balance)->toBe(300);
    friendOrder($boris, '1500.00', ['ip' => '198.51.100.20']);
    expect(pointsAccount($anna)->balance)->toBe(300)->and(pointsAccount($anna)->pending)->toBe(0);

    // Viktor registers on Anna's number.
    $viktor = $register('viktor@example.com', '+7 905 123-45-67', '198.51.100.30');
    expect($referral($viktor)->reject_reason)->toBe(ReferralReject::SelfInvite);

    // Galina comes from Anna's network: review, decided by the administrator only.
    $anna->forceFill(['consent_ip' => '198.51.100.40'])->save();
    $galina = $register('galina@example.com', '+7 905 765-00-11', '198.51.100.40');
    expect($referral($galina)->status)->toBe(ReferralStatus::Review);
    expect(fn () => app(ReferralModeration::class)->approve($manager, $referral($galina)->id))->toThrow(AuthorizationException::class);
    app(ReferralModeration::class)->approve($admin, $referral($galina)->id);
    expect($referral($galina)->status)->toBe(ReferralStatus::Registered);

    // Dmitry returns his first order inside the waiting time.
    $dmitry = verifiedCustomer();
    invite($anna, $dmitry);
    returned(friendOrder($dmitry, '1500.00', ['ip' => '198.51.100.50']), [1]);
    expect($referral($dmitry)->reject_reason)->toBe(ReferralReject::Returned)->and(pointsAccount($anna)->pending)->toBe(0);

    // The eleventh friend of a month gets the bonus, Anna does not.
    $this->travelTo(now()->startOfMonth()->addMonth()->addDay());

    foreach (range(1, 11) as $number) {
        $friend = verifiedCustomer();
        invite($anna, $friend);
        friendOrder($friend, '1500.00', ['ip' => '198.51.100.'.(100 + $number)]);
    }

    expect($referral($friend)->friend_points)->toBe(300)->and($referral($friend)->referrer_points)->toBe(0)
        ->and($referral($friend)->reject_reason)->toBe(ReferralReject::Limit)->and(pointsAccount($anna)->pending)->toBe(3000);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();
    $liabilities = app(LoyaltyLiabilities::class)->for(ReportPeriod::make('today', null, null));
    expect($liabilities['balance'] + $liabilities['pending'])->toBe((int) DB::table('loyalty_accounts')->sum(DB::raw('balance + pending')))
        ->and((int) DB::table('loyalty_accounts')->sum(DB::raw('balance + pending - debt')))->toBe((int) DB::table('loyalty_transactions')->sum('points'));
});

it('changes nothing after the update while every switch is off (NF-148, NF-151)', function (): void {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $settings = app(LoyaltySettings::class);
    expect([$settings->certificates_enabled, $settings->points_enabled, $settings->referral_enabled])->toBe([false, false, false]);

    $customer = verifiedCustomer();
    $product = sellable(['name' => 'Товар']);
    $admin = returnAdmin();
    $pages = [route('home'), route('catalog.index'), route('product.show', $product->slug), route('cart'), route('customer.register')];

    foreach ($pages as $url) {
        expect((string) $this->get($url)->assertOk()->getContent())->not->toContain('data-referral')->not->toContain('data-points')->not->toContain('data-certificate');
    }

    signInCustomer($this, $customer);
    nextRequest();
    $this->get(route('account'))->assertOk()->assertDontSee('data-referral', false)->assertDontSee('data-bonuses', false);
    $this->get(route('customer.bonuses'))->assertNotFound();
    $this->get('/gift-card')->assertNotFound();
    expect($this->get('/r/ABCDEFGH')->assertRedirect(route('home'))->getCookie(ReferralAttribution::COOKIE))->toBeNull();

    $order = completeOrder(buy($customer, cartWith($product), 0), $admin);
    returned($order, [1], [], $admin);
    $this->artisan('shop:loyalty')->assertSuccessful();
    app(CustomerAnonymizer::class)->anonymize($customer->refresh());

    expect(array_values(array_filter($queries, fn (string $sql): bool => preg_match('/(from|into|update) .?(gift_certificates|gift_certificate_transactions|loyalty_)/i', $sql) === 1)))->toBe([]);
});
