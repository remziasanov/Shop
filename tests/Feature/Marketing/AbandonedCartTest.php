<?php

declare(strict_types=1);

use App\Enums\AgeRestriction;
use App\Enums\MailTemplateKey;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Enums\PromoFailure;
use App\Enums\PromoType;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\PromoCodeBatch;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Marketing\MarketingCancellation;
use App\Services\Marketing\MarketingComposers;
use App\Services\Marketing\MarketingDispatcher;
use App\Services\Marketing\MarketingSample;
use App\Services\Marketing\MarketingSender;
use App\Services\Marketing\MarketingStats;
use App\Services\Marketing\MessageAttribution;
use App\Services\Marketing\Reengagement;
use App\Services\Promo\PersonalPromoIssuer;
use App\Services\Promo\PersonalPromoSpec;
use App\Services\Promo\PromoService;
use App\Services\Promo\PromoViewer;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * AC-01…AC-13: the abandoned cart reminder.
 */

beforeEach(function (): void {
    $this->travelTo(now()->setTime(12, 0));
    Queue::fake();
});

function reminderOn(array $values = []): void
{
    marketingSettings($values + ['abandoned_cart_enabled' => true, 'mailings_enabled' => false]);
}

/** A cart of a consenting customer, left alone `$hours` ago. */
function leftCart(?Customer $customer = null, int $hours = 4, ?Product $product = null, int $qty = 2): Cart
{
    $customer ??= consenting();
    $cart = Cart::factory()->create();
    $cart->forceFill(['customer_id' => $customer->id])->save();
    $product ??= Product::factory()->create(['name' => 'Кофе <b>Арабика</b>', 'base_price' => '500.00', 'final_price' => '500.00']);
    CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $product->id, 'qty' => $qty, 'price_at_add' => '500.00']);
    DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()->subHours($hours)]);

    return $cart->fresh();
}

function reengage(): int
{
    return app(Reengagement::class)->run()['planned'];
}

/** Takes the row into sending and runs the job of ML-06. */
function sendNow(MarketingMessage $message): MarketingMessage
{
    $message->forceFill(['status' => MarketingMessageStatus::Sending, 'claimed_at' => now()])->save();
    app(MarketingSender::class)->send($message->id);

    return $message->fresh();
}

function lastSentMail(): array
{
    $message = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    return ['subject' => $message->getSubject(), 'html' => $message->getHtmlBody(), 'text' => $message->getTextBody()];
}

it('plans nothing and reads no data while the switches are off (AC-01, NF-115)', function (): void {
    $cart = leftCart();
    DB::enableQueryLog();

    expect(reengage())->toBe(0);
    $queries = array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('/(carts|orders|customers|marketing_messages)/', $q['query']) === 1);

    expect($queries)->toBe([])->and($cart->fresh()->abandoned_notified_at)->toBeNull()->and(MarketingMessage::query()->count())->toBe(0);
});

it('plans one reminder per version of a cart and leaves updated_at alone (AC-03, AC-04)', function (): void {
    $cart = leftCart();
    reminderOn();

    expect(reengage())->toBe(1)->and(reengage())->toBe(0);

    $message = MarketingMessage::query()->sole();
    expect($message->kind)->toBe(MarketingMessageKind::AbandonedCart)->and($message->subject_id)->toBe($cart->id)
        ->and($message->dedupe_key)->toBe('cart:'.$cart->id.':'.$cart->updated_at->getTimestamp().':email')
        ->and($cart->fresh()->updated_at->equalTo($cart->updated_at))->toBeTrue()
        ->and($cart->fresh()->abandoned_notified_at)->not->toBeNull();
});

it('selects only carts of consenting customers within the delay and the week (AC-02, AC-03)', function (): void {
    reminderOn();
    leftCart(hours: 2);
    leftCart(hours: 24 * 8);
    leftCart(consenting(email: false));
    leftCart(consenting(attributes: ['is_blocked' => true]));
    leftCart(consenting(attributes: ['email_verified_at' => null]));
    $guest = leftCart();
    $guest->forceFill(['customer_id' => null])->save();
    Cart::factory()->create()->forceFill(['customer_id' => consenting()->id, 'updated_at' => now()->subHours(5)])->save();

    $ordered = consenting();
    leftCart($ordered);
    Order::factory()->create(['customer_id' => $ordered->id, 'created_at' => now()->subHour()]);

    $good = leftCart();

    expect(reengage())->toBe(1)->and(MarketingMessage::query()->sole()->subject_id)->toBe($good->id);
});

it('respects the reminder interval and the frequency cap (AC-03, ML-05)', function (): void {
    reminderOn();
    $customer = consenting();
    $cart = leftCart($customer);
    reengage();
    MarketingMessage::query()->update(['status' => MarketingMessageStatus::Sent->value, 'sent_at' => now()]);

    $change = fn () => DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()->subHours(4)]);
    $this->travel(5)->days();
    $change();
    expect(reengage())->toBe(0);

    $this->travel(10)->days();
    $change();
    expect(reengage())->toBe(1);
});

it('plans both channels or only Telegram (AC-08)', function (): void {
    reminderOn(['abandoned_cart_telegram' => true]);
    leftCart(consenting(telegram: true));
    reengage();
    expect(MarketingMessage::query()->pluck('channel')->map->value->sort()->values()->all())->toBe(['email', 'telegram']);

    MarketingMessage::query()->delete();
    DB::table('carts')->update(['abandoned_notified_at' => null]);
    reminderOn(['abandoned_cart_telegram' => true, 'abandoned_cart_single_channel' => true]);
    reengage();
    expect(MarketingMessage::query()->sole()->channel)->toBe(MarketingChannel::Telegram);
});

it('sends the letter with the group price, escaped names and the cart link, without signing in (AC-05, AC-06)', function (): void {
    reminderOn();
    $customer = consenting();
    $cart = leftCart($customer);
    reengage();

    $message = sendNow(MarketingMessage::query()->sole());
    $mail = lastSentMail();
    app(ViewerContext::class)->actingAs(CustomerGroup::query()->find($customer->customer_group_id));
    $price = app(CartService::class)->summary($cart->fresh())->lines[0]->currentPrice;
    app(ViewerContext::class)->actingAs(null);

    expect($message->status)->toBe(MarketingMessageStatus::Sent)
        ->and($mail['subject'])->toBe(__('mail_templates.defaults.abandoned_cart.subject'))
        ->and($mail['html'])->toContain('&lt;b&gt;Арабика')->not->toContain('<b>Арабика')->toContain('/go/m-abandoned-cart-email')
        ->toContain(__('mail_templates.cart.price_note'))
        ->and($mail['html'])->toContain(str_replace("\u{00A0}", ' ', Money::format($price)))
        ->and($mail['html'])->toContain('/go/')
        ->and($mail['text'])->toContain('Вернуться в корзину')->not->toContain('**');

    $this->get('/go/m-abandoned-cart-email')->assertRedirectContains('/cart?from=reminder');
    $this->get('/cart?from=reminder')->assertRedirect(route('customer.login'));
    $this->assertGuest('customer');
    signInCustomer($this, $customer);
    $this->get('/cart?from=reminder')->assertOk();
});

it('skips a changed cart, an order, gone goods and a small sum (AC-05)', function (string $case, MarketingSkipReason $reason): void {
    reminderOn($case === 'below' ? ['abandoned_cart_min_total' => '5000.00'] : []);
    $customer = consenting();
    $product = Product::factory()->create(['base_price' => '500.00', 'final_price' => '500.00']);
    $cart = leftCart($customer, product: $product);
    reengage();

    match ($case) {
        'changed' => DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()]),
        'ordered' => Order::factory()->create(['customer_id' => $customer->id]),
        'inactive' => $product->update(['is_active' => false]),
        'sold out' => $product->forceFill(['stock_qty' => 0])->save(),
        'adult' => $product->update(['age_restriction' => AgeRestriction::Age18]),
        default => null,
    };

    $message = sendNow(MarketingMessage::query()->sole());

    expect($message->status)->toBe(MarketingMessageStatus::Skipped)->and($message->skip_reason)->toBe($reason);
})->with([
    ['changed', MarketingSkipReason::CartChanged],
    ['ordered', MarketingSkipReason::Ordered],
    ['inactive', MarketingSkipReason::NothingAvailable],
    ['sold out', MarketingSkipReason::NothingAvailable],
    ['adult', MarketingSkipReason::NothingAvailable],
    ['below', MarketingSkipReason::BelowMinimum],
]);

it('includes restricted goods once the setting allows it (AC-05)', function (): void {
    reminderOn(['adult_in_messages' => true]);
    leftCart(product: Product::factory()->create(['age_restriction' => AgeRestriction::Age18]));
    reengage();

    expect(sendNow(MarketingMessage::query()->sole())->status)->toBe(MarketingMessageStatus::Sent);
});

it('issues one personal code for both channels, applies it to the cart and nobody else can use it (AC-07, AC-08)', function (): void {
    connectTelegramBot();
    reminderOn(['abandoned_cart_telegram' => true, 'abandoned_cart_promo_enabled' => true]);
    fakeTelegramApi();
    $customer = consenting(telegram: true);
    $cart = leftCart($customer);
    reengage();

    MarketingMessage::query()->orderBy('id')->get()->each(fn (MarketingMessage $message) => sendNow($message));

    $code = PromoCode::query()->sole();
    expect($code->customer_id)->toBe($customer->id)->and($code->code)->toStartWith('CART-')->and($code->usage_limit)->toBe(1)
        ->and(PromoCodeBatch::query()->sole()->is_system)->toBeTrue()
        ->and(MarketingMessage::query()->pluck('promo_code_id')->unique()->all())->toBe([$code->id])
        ->and($cart->fresh()->promo_code)->toBe($code->code)
        ->and($cart->fresh()->updated_at->equalTo($cart->updated_at))->toBeTrue()
        ->and(lastSentMail()['html'])->toContain($code->code);
    // AC-13: the product name is escaped in Telegram as well.
    Http::assertSent(fn ($request): bool => str_contains((string) ($request['text'] ?? ''), '&lt;b&gt;Арабика')
        && ! str_contains((string) ($request['text'] ?? ''), '<b>Арабика'));

    $stranger = new PromoViewer($customer->customer_group_id, consenting()->id, true);
    $owner = new PromoViewer($customer->customer_group_id, $customer->id, true);
    $lines = [];
    expect(app(PromoService::class)->evaluate($lines, $code->code, $stranger)->failure)->toBe(PromoFailure::GroupNotAllowed)
        ->and(app(PromoService::class)->evaluate($lines, $code->code, $owner)->code?->id)->toBe($code->id);
});

it('does not issue a second code within the interval and switches the code off when nothing is sent (AC-07)', function (): void {
    reminderOn(['abandoned_cart_promo_enabled' => true, 'abandoned_cart_interval_days' => 1, 'customer_interval_days' => 0]);
    $customer = consenting();
    $cart = leftCart($customer);
    reengage();
    sendNow(MarketingMessage::query()->sole());

    $this->travel(2)->days();
    DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()->subHours(4), 'promo_code' => null]);
    reengage();
    $second = sendNow(MarketingMessage::query()->latest('id')->first());

    expect($second->status)->toBe(MarketingMessageStatus::Sent)->and($second->promo_code_id)->toBeNull()->and(PromoCode::query()->count())->toBe(1);

    // A code issued for a message that fails for good is switched off and leaves the cart.
    $first = MarketingMessage::query()->oldest('id')->first();
    $first->forceFill(['status' => MarketingMessageStatus::Skipped->value])->save();
    DB::table('carts')->where('id', $cart->id)->update(['promo_code' => PromoCode::query()->sole()->code]);
    app(MarketingComposers::class)->for($first->kind)->abandon($first);

    expect(PromoCode::query()->sole()->is_active)->toBeFalse()->and($cart->fresh()->promo_code)->toBeNull();
});

it('cancels the queued reminders when the reminder is switched off (TC-06)', function (): void {
    reminderOn();
    leftCart();
    reengage();
    reminderOn(['abandoned_cart_enabled' => false]);
    app(MarketingCancellation::class)->cancelSwitchedOff();

    expect(MarketingMessage::query()->sole()->status)->toBe(MarketingMessageStatus::Cancelled);
});

it('links the first order after the message (ML-10) and counts the figures (AC-10)', function (): void {
    reminderOn();
    $customer = consenting();
    leftCart($customer);
    reengage();
    sendNow(MarketingMessage::query()->sole());
    $this->travel(1)->days();
    $order = Order::factory()->create(['customer_id' => $customer->id, 'total' => '750.00']);
    app(Reengagement::class)->run();

    expect(MarketingMessage::query()->sole()->order_id)->toBe($order->id);
    $figures = app(MarketingStats::class)->for(MarketingMessageKind::AbandonedCart, 7);
    expect($figures['sent'])->toBe(1)->and($figures['orders'])->toBe(1)->and($figures['revenue'])->toBe(75000);
});

it('sends a sample without a row in the log, five an hour (AC-12)', function (): void {
    reminderOn();
    Mail::fake();
    $admin = User::factory()->admin()->create();

    foreach (range(1, 5) as $ignored) {
        app(MarketingSample::class)->send($admin, MailTemplateKey::AbandonedCart);
    }

    expect(fn () => app(MarketingSample::class)->send($admin, MailTemplateKey::AbandonedCart))->toThrow(AuthorizationException::class)
        ->and(MarketingMessage::query()->count())->toBe(0);
    Mail::assertSentCount(5);
});

it('puts the code into a cart whose code is an empty string (AC-07)', function (): void {
    reminderOn(['abandoned_cart_promo_enabled' => true]);
    $cart = leftCart();
    DB::table('carts')->where('id', $cart->id)->update(['promo_code' => '']);
    reengage();
    sendNow(MarketingMessage::query()->sole());

    expect($cart->fresh()->promo_code)->toBe(PromoCode::query()->sole()->code);
});

it('sends a reminder with a personal code within 25 queries (NF-118, D-306)', function (): void {
    reminderOn(['abandoned_cart_promo_enabled' => true, 'customer_interval_days' => 0, 'abandoned_cart_promo_interval_days' => 7]);
    leftCart();
    reengage();
    // The first send of all also creates the system link and the batch of the month.
    sendNow(MarketingMessage::query()->sole());
    leftCart();
    reengage();
    $message = MarketingMessage::query()->latest('id')->first();
    $message->forceFill(['status' => MarketingMessageStatus::Sending, 'claimed_at' => now()])->save();

    DB::enableQueryLog();
    app(MarketingSender::class)->send($message->id);

    expect($message->fresh()->status)->toBe(MarketingMessageStatus::Sent)
        ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(25);
});

it('links orders to messages of both channels past one page of the log (ML-10)', function (): void {
    reminderOn();
    $customers = collect(range(1, MessageAttribution::BATCH + 5))->map(fn (): Customer => consenting());
    $customers->each(function (Customer $customer, int $i): void {
        queuedMessage($customer, $i % 2 === 0 ? MarketingChannel::Email : MarketingChannel::Telegram)
            // Rows of one second share `sent_at`: the id completes the order.
            ->forceFill(['status' => MarketingMessageStatus::Sent, 'sent_at' => now()->subDay()])->save();
        Order::factory()->create(['customer_id' => $customer->id]);
    });

    expect(app(MessageAttribution::class)->run())->toBe($customers->count())
        ->and(app(MessageAttribution::class)->run())->toBe(0);
});

it('sends the second channel without a promo line when the shared code is over, and issues no other (AC-07, N1)', function (): void {
    reminderOn(['abandoned_cart_promo_enabled' => true, 'abandoned_cart_telegram' => true, 'abandoned_cart_single_channel' => false]);
    connectTelegramBot();
    fakeTelegramApi();
    leftCart(consenting(telegram: true));
    reengage();
    [$first, $second] = MarketingMessage::query()->orderBy('id')->get()->all();
    sendNow($first);
    $code = PromoCode::query()->sole();
    $code->forceFill(['ends_at' => now()->subMinute()])->save();

    $sent = sendNow($second);

    expect($sent->status)->toBe(MarketingMessageStatus::Sent)
        ->and($sent->promo_code_id)->toBe($code->id)
        ->and(PromoCode::query()->count())->toBe(1);

    Http::assertSent(fn ($request): bool => isset($request['text']) && ! str_contains((string) $request['text'], $code->code));
});

it('keeps the send job of a reminder with several products within its query budget (NF-118)', function (bool $promo, int $budget): void {
    reminderOn(['abandoned_cart_promo_enabled' => $promo, 'customer_interval_days' => 0, 'abandoned_cart_promo_interval_days' => 7]);
    $send = function (): int {
        $cart = leftCart();

        foreach (range(1, 4) as $i) {
            CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => Product::factory()->create()->id, 'qty' => 1]);
        }

        DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()->subHours(4)]);
        reengage();
        $message = MarketingMessage::query()->latest('id')->first();
        $message->forceFill(['status' => MarketingMessageStatus::Sending, 'claimed_at' => now()])->save();
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MarketingSender::class)->send($message->id);
        DB::disableQueryLog();
        expect($message->fresh()->status)->toBe(MarketingMessageStatus::Sent);

        return count(DB::getQueryLog());
    };
    // The first send of all also creates the system link (and the batch of the month).
    $send();

    expect($send())->toBeLessThanOrEqual($budget);
})->with(['without a code' => [false, 15], 'with a personal code' => [true, 25]]);

it('switches off a code whose other channel is cancelled in bulk before it got one (ML-19, AC-07)', function (): void {
    reminderOn(['abandoned_cart_telegram' => true]);
    $customer = consenting(telegram: true);
    $email = queuedMessage($customer, MarketingChannel::Email, ['kind' => MarketingMessageKind::AbandonedCart, 'dedupe_key' => 'cart:1:1:email']);
    $telegram = queuedMessage($customer, MarketingChannel::Telegram, ['kind' => MarketingMessageKind::AbandonedCart, 'dedupe_key' => 'cart:1:1:telegram']);
    $issuer = app(PersonalPromoIssuer::class);
    $code = $issuer->issueForMessage($email, $customer, new PersonalPromoSpec('Пакет', 'CART-', PromoType::Percent, '10', 7));
    // The e-mail was skipped while Telegram still waited: the code stays for it.
    $email->forceFill(['status' => MarketingMessageStatus::Skipped])->save();
    $issuer->release($email);
    expect($code->fresh()->is_active)->toBeTrue();

    reminderOn(['abandoned_cart_enabled' => false]);
    app(MarketingCancellation::class)->cancelSwitchedOff();

    expect($telegram->fresh()->status)->toBe(MarketingMessageStatus::Cancelled)->and($code->fresh()->is_active)->toBeFalse();
});

it('switches off a code whose other channel expires in the queue before it got one (ML-04, AC-07)', function (): void {
    reminderOn(['abandoned_cart_telegram' => true]);
    $customer = consenting(telegram: true);
    $email = queuedMessage($customer, MarketingChannel::Email, ['kind' => MarketingMessageKind::AbandonedCart, 'dedupe_key' => 'cart:1:1:email']);
    $telegram = queuedMessage($customer, MarketingChannel::Telegram, ['kind' => MarketingMessageKind::AbandonedCart, 'dedupe_key' => 'cart:1:1:telegram']);
    $issuer = app(PersonalPromoIssuer::class);
    $code = $issuer->issueForMessage($email, $customer, new PersonalPromoSpec('Пакет', 'CART-', PromoType::Percent, '10', 7));
    $email->forceFill(['status' => MarketingMessageStatus::Skipped])->save();
    $issuer->release($email);
    DB::table('marketing_messages')->where('id', $telegram->id)->update(['created_at' => now()->subHours(MarketingMessageKind::AbandonedCart->ttlHours() + 1)]);

    app(MarketingDispatcher::class)->run();

    expect($telegram->fresh()->status)->toBe(MarketingMessageStatus::Skipped)->and($code->fresh()->is_active)->toBeFalse();
});
