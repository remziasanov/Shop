<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';
require_once __DIR__.'/../../Support/telegram.php';

use App\Enums\CustomerTelegramEvent;
use App\Enums\ReviewRequestConsent;
use App\Enums\TelegramMessageKind;
use App\Enums\TelegramMessageStatus;
use App\Jobs\SendReviewRequest;
use App\Mail\ReviewRequestMail;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Review;
use App\Models\ReviewRequestOptout;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Reviews\ReviewKeys;
use App\Services\Reviews\ReviewLinks;
use App\Services\Reviews\ReviewModeration;
use App\Services\Reviews\ReviewRequests;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    Mail::fake();
    $this->travelTo(now()->setTime(12, 0));
    reviewsOn(['requests_enabled' => true, 'requests_since' => now()->subDays(100)->toIso8601String()]);
    $this->product = sellable(['name' => 'Термос']);
});

/** An order completed `$days` ago whose buyer allowed reminders. */
function dueOrder(object $test, int $days = 8, array $attributes = []): Order
{
    return boughtOrder($test->product, null, array_merge(['completed_at' => now()->subDays($days), 'review_request_allowed' => true, 'customer_email' => 'guest@example.com'], $attributes));
}

function sweep(): int
{
    return app(ReviewRequests::class)->sweep();
}

it('does nothing while reviews or reminders are off (RV-26)', function (array $settings): void {
    dueOrder($this);
    reviewsOn($settings);
    Artisan::call('shop:review-requests');

    expect(Order::query()->whereNotNull('review_request_sent_at')->count())->toBe(0);
})->with([[['enabled' => false]], [['requests_enabled' => false]]]);

it('waits the delay, skips old orders and orders completed before the switch, and sends once (RV-26, RV-28)', function (): void {
    dueOrder($this, 6);
    dueOrder($this, 61);
    $due = dueOrder($this);
    Queue::fake();

    expect(sweep())->toBe(1)->and(sweep())->toBe(0);
    Queue::assertPushed(SendReviewRequest::class, fn (SendReviewRequest $job): bool => $job->orderId === $due->id);
    expect($due->refresh()->review_request_sent_at)->not->toBeNull();

    reviewsOn(['requests_since' => now()->subDays(3)->toIso8601String()]);
    dueOrder($this);
    expect(sweep())->toBe(0);
});

it('sends between 10:00 and 20:00 only, at most 100 orders a run (RV-28)', function (): void {
    Queue::fake();
    dueOrder($this);
    $this->travelTo(now()->setTime(9, 59));
    expect(sweep())->toBe(0);
    $this->travelTo(now()->setTime(20, 35));
    expect(sweep())->toBe(0);
    $this->travelTo(now()->setTime(20, 0));
    expect(sweep())->toBe(1);
});

it('is scheduled hourly at :35 (RV-28, NF-91)', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'shop:review-requests'));

    expect($event?->expression)->toBe('35 * * * *')->and($event->withoutOverlapping)->toBeTrue();
});

it('mails the reminder with the products, a signed link and a refusal link, without prices (RV-26)', function (): void {
    $order = dueOrder($this);
    sweep();

    Mail::assertSent(ReviewRequestMail::class, function (ReviewRequestMail $mail) use ($order): bool {
        $html = $mail->render();

        return $mail->hasTo('guest@example.com') && str_contains($html, 'Термос') && str_contains($html, '/reviews/order/'.$order->uuid)
            && str_contains($html, '/reviews/unsubscribe/'.$order->uuid) && ! str_contains($html, '₽') && str_contains($html, $order->number);
    });
});

it('links a customer to the reviews block of the product (RV-26)', function (): void {
    $customer = makeCustomer(['email' => 'anna@example.com']);
    boughtOrder($this->product, $customer, ['completed_at' => now()->subDays(8), 'review_request_allowed' => true]);
    sweep();

    Mail::assertSent(ReviewRequestMail::class, fn (ReviewRequestMail $mail): bool => $mail->links[0]['url'] === ReviewLinks::product($this->product));
});

it('skips what may not be reminded about and marks it done (RV-26, RV-27)', function (string $case): void {
    $order = dueOrder($this);

    match ($case) {
        'no permission' => $order->forceFill(['review_request_allowed' => false])->save(),
        'refused' => ReviewRequestOptout::factory()->create(['email_key' => ReviewKeys::email('guest@example.com')]),
        'reviewed' => Review::factory()->create(['product_id' => $this->product->id, 'author_key' => ReviewKeys::email('guest@example.com')]),
        'hidden product' => $this->product->forceFill(['is_active' => false])->save(),
    };

    sweep();

    Mail::assertNothingSent();
    expect($order->refresh()->review_request_sent_at)->not->toBeNull();
})->with(['no permission', 'refused', 'reviewed', 'hidden product']);

it('applies the two consent modes, the cabinet choice and the manual-order rule (RV-27)', function (): void {
    $requests = app(ReviewRequests::class);
    $guest = dueOrder($this, 8, ['review_request_allowed' => false]);
    $manual = dueOrder($this, 8, ['review_request_allowed' => false, 'created_by_user_id' => User::factory()->create()->id]);
    $customer = makeCustomer();

    expect($requests->allowed($guest, null))->toBeFalse();
    $customer->review_requests = true;
    expect($requests->allowed($guest, $customer))->toBeTrue();
    $customer->review_requests = false;
    $guest->review_request_allowed = true;
    expect($requests->allowed($guest, $customer))->toBeFalse();

    reviewsOn(['request_consent' => ReviewRequestConsent::OptOut]);
    $requests = app(ReviewRequests::class);
    $guest->review_request_allowed = false;
    expect($requests->allowed($guest, null))->toBeTrue()
        ->and($requests->allowed($manual, null))->toBeFalse();
});

it('does not remind blocked or anonymized customers (RV-27)', function (): void {
    $customer = makeCustomer(['is_blocked' => true]);
    boughtOrder($this->product, $customer, ['completed_at' => now()->subDays(8), 'review_request_allowed' => true]);
    sweep();

    Mail::assertNothingSent();
});

it('changes nothing when the link is only opened and offers one button (RV-27)', function (): void {
    $customer = makeCustomer();
    $account = boughtOrder($this->product, $customer);
    $guest = dueOrder($this);

    foreach ([$account, $guest] as $order) {
        $page = $this->get(ReviewLinks::unsubscribe($order))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent();
        expect($page)->toContain('Отписаться', 'method="post"')->not->toContain('resubscribe');
    }

    expect($customer->refresh()->review_requests)->toBeNull()->and(ReviewRequestOptout::query()->count())->toBe(0);
});

it('refuses by the one-click POST of a mail client without sign-in or token, and offers to turn back on (RV-27)', function (): void {
    $order = dueOrder($this);

    $page = $this->post(ReviewLinks::unsubscribe($order), ['List-Unsubscribe' => 'One-Click'])->assertOk()->getContent();
    expect(ReviewRequestOptout::query()->sole()->email_key)->not->toContain('guest');
    preg_match('~action="([^"]*resubscribe[^"]*)"~', $page, $m);
    $this->post(html_entity_decode($m[1]))->assertOk();
    expect(ReviewRequestOptout::query()->count())->toBe(0);
});

it('takes the CSRF check off the signed unsubscribe POST only (RV-27, NF-93)', function (): void {
    $excluded = fn (string $name): array => app('router')->getRoutes()->getByName($name)->excludedMiddleware();

    expect($excluded('reviews.unsubscribe.store'))->toContain(PreventRequestForgery::class)
        ->and($excluded('reviews.resubscribe'))->toBe([])
        ->and($excluded('reviews.store'))->toBe([]);
});

it('answers 403 to a missing or wrong signature and changes nothing (RV-27)', function (): void {
    $order = dueOrder($this);
    $other = dueOrder($this, 8, ['customer_email' => 'other@example.com']);
    $forged = str_replace($order->uuid, $other->uuid, ReviewLinks::unsubscribe($order));

    foreach ([route('reviews.unsubscribe', $order->uuid), $forged, ReviewLinks::unsubscribe($order).'x'] as $url) {
        $this->get($url)->assertForbidden();
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertForbidden();
    }

    $this->post(route('reviews.resubscribe', $order->uuid))->assertForbidden();
    expect(ReviewRequestOptout::query()->count())->toBe(0);
});

it('sets the choice of the account on the refusal (RV-27)', function (): void {
    $customer = makeCustomer();
    $order = boughtOrder($this->product, $customer);
    $this->post(ReviewLinks::unsubscribe($order))->assertOk();

    expect($customer->refresh()->review_requests)->toBeFalse()
        ->and(ReviewRequestOptout::query()->sole()->email_key)->toBe(ReviewKeys::email($customer->email));
});

it('puts the RFC 8058 headers into the reminder (RV-27)', function (): void {
    // A real mailer instead of the fake: the headers are read from the sent message.
    Mail::swap(new MailManager(app()));
    config(['mail.default' => 'array']);
    $order = dueOrder($this);
    app(ReviewRequests::class)->send($order->id);

    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    $headers = $message->getHeaders();

    expect($headers->get('List-Unsubscribe')?->getBodyAsString())->toBe('<'.ReviewLinks::unsubscribe($order).'>')
        ->and($headers->get('List-Unsubscribe-Post')?->getBodyAsString())->toBe('List-Unsubscribe=One-Click');
});

it('keeps the refusal link working while reviews are off (RV-01, PM-22, RV-27)', function (): void {
    $order = dueOrder($this);
    $url = ReviewLinks::unsubscribe($order);
    reviewsOn(['enabled' => false, 'requests_enabled' => false]);

    $this->get($url)->assertOk()->assertSee('Отписаться');
    expect(ReviewRequestOptout::query()->count())->toBe(0);
    $page = $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->getContent();
    expect(ReviewRequestOptout::query()->count())->toBe(1);
    preg_match('~action="([^"]*resubscribe[^"]*)"~', $page, $m);
    $this->post(html_entity_decode($m[1]))->assertOk();
    expect(ReviewRequestOptout::query()->count())->toBe(0);

    // Everything else of the reviews stays closed.
    $this->get(ReviewLinks::order($order))->assertNotFound();
});

it('closes /reviews/ to robots only while reviews are on (RV-04, PM-22)', function (): void {
    expect($this->get('/robots.txt')->getContent())->toContain('Disallow: /reviews/');

    reviewsOn(['enabled' => false]);
    expect($this->get('/robots.txt')->getContent())->not->toContain('/reviews/');
});

it('uses the channels that are switched on (RV-26)', function (): void {
    reviewsOn(['request_mail' => false]);
    dueOrder($this);
    sweep();

    Mail::assertNothingSent();
});

it('honours a refusal made on the account for later orders placed without signing in (RV-27)', function (string $how): void {
    reviewsOn(['request_consent' => ReviewRequestConsent::OptOut]);
    $customer = makeCustomer(['email' => 'anna@example.com']);
    $account = boughtOrder($this->product, $customer, ['completed_at' => now()->subDays(8)]);

    $how === 'link'
        ? $this->post(ReviewLinks::unsubscribe($account))->assertOk()
        : app(ReviewRequests::class)->setCustomerChoice($customer, false);

    expect(ReviewRequestOptout::query()->sole()->email_key)->toBe(ReviewKeys::email('anna@example.com'));
    // Even without the stored row the account of the address answers.
    $guest = dueOrder($this, 8, ['customer_email' => 'Anna@Example.com', 'review_request_allowed' => true]);
    ReviewRequestOptout::query()->delete();
    app(ReviewRequests::class)->send($guest->id);
    Mail::assertNothingSent();

    app(ReviewRequests::class)->setCustomerChoice($customer, true);
    app(ReviewRequests::class)->send($guest->id);
    Mail::assertSent(ReviewRequestMail::class, 1);
})->with(['link', 'cabinet']);

it('does not remind the address of a blocked account (RV-27)', function (): void {
    makeCustomer(['email' => 'guest@example.com', 'is_blocked' => true]);
    app(ReviewRequests::class)->send(dueOrder($this)->id);

    Mail::assertNothingSent();
});

it('remembers the refusal of a guest without an e-mail by the Telegram chat and the phone (RV-27)', function (): void {
    reviewsOn(['request_consent' => ReviewRequestConsent::OptOut]);
    $telegram = TelegramAccount::factory()->chatStarted()->create();
    $guest = fn (): Order => dueOrder($this, 8, ['customer_email' => null, 'telegram_account_id' => $telegram->id, 'customer_phone' => '+79001234567']);
    $first = $guest();

    $this->post(ReviewLinks::unsubscribe($first))->assertOk()->assertSee(__('reviews.unsubscribe.off'));
    expect(ReviewRequestOptout::query()->pluck('email_key')->all())->toEqualCanonicalizing([
        ReviewKeys::telegram($telegram->telegram_user_id), ReviewKeys::phone('+79001234567'),
    ])->and(app(ReviewRequests::class)->allowed($guest(), null))->toBeFalse();
});

it('says so when there is nothing to remember the refusal by (RV-27)', function (): void {
    $order = dueOrder($this, 8, ['customer_email' => null, 'customer_phone' => '']);

    $this->post(ReviewLinks::unsubscribe($order))->assertOk()
        ->assertSee('Не удалось сохранить отказ')->assertDontSee(__('reviews.unsubscribe.off'));
    expect(ReviewRequestOptout::query()->count())->toBe(0);
});

/** A customer whose Telegram may be written to. */
function telegramBuyer(): Customer
{
    config(['app.url' => 'https://shop.example.com']);
    connectTelegramBot(['customer_notifications_enabled' => true]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
    $customer = makeCustomer();
    TelegramAccount::factory()->chatStarted()->create()->forceFill(['customer_id' => $customer->id])->save();

    return $customer;
}

it('sends the review messages of the customer in Telegram once each, escaped (RV-25, RV-26, TN-05)', function (): void {
    $customer = telegramBuyer();
    $admin = User::factory()->admin()->create();
    $review = Review::factory()->create(['product_id' => $this->product->id, 'customer_id' => $customer->id]);
    $moderation = app(ReviewModeration::class);

    $moderation->publish($review, $admin);
    $moderation->reply($review, $admin, 'Спасибо <b>вам</b>');
    boughtOrder(sellable(), $customer, ['completed_at' => now()->subDays(8), 'review_request_allowed' => true]);
    sweep();
    app(ReviewRequests::class)->send(Order::query()->latest('id')->firstOrFail()->id);

    expect(TelegramMessage::query()->orderBy('id')->pluck('kind')->map(fn (TelegramMessageKind $kind): string => $kind->value)->all())
        ->toBe(['review_status', 'review_reply', 'review_request'])
        ->and(TelegramMessage::query()->where('status', TelegramMessageStatus::Sent->value)->count())->toBe(3);
    $texts = implode(' ', Http::recorded()->map(fn (array $pair): string => (string) ($pair[0]->data()['text'] ?? ''))->all());
    expect($texts)->toContain('Спасибо &lt;b&gt;вам&lt;/b&gt;', 'reviews/unsubscribe/');
});

it('sends no reminder in Telegram when its channel or the switch of the customer is off (RV-26, TN-05)', function (string $case): void {
    $customer = telegramBuyer();

    match ($case) {
        'channel' => reviewsOn(['request_telegram' => false]),
        'customer' => $customer->forceFill(['telegram_notify_events' => [CustomerTelegramEvent::ReviewRequest->value]])->save(),
    };

    boughtOrder($this->product, $customer, ['completed_at' => now()->subDays(8), 'review_request_allowed' => true]);
    sweep();

    expect(TelegramMessage::query()->where('status', TelegramMessageStatus::Sent->value)->count())->toBe(0);
    Mail::assertSent(ReviewRequestMail::class, 1);
})->with(['channel', 'customer']);

it('takes back the refusals of guest orders under the proven contacts only when reminders are switched on (RV-27, D-258)', function (): void {
    $customer = makeCustomer(['email' => 'anna@example.com', 'phone' => '+79001234567', 'phone_verified_at' => now()]);
    $telegram = TelegramAccount::factory()->chatStarted()->create(['customer_id' => $customer->id]);
    $keys = [ReviewKeys::email($customer->email), ReviewKeys::phone($customer->phone), ReviewKeys::telegram($telegram->telegram_user_id), ReviewKeys::phone('+79007654321')];

    foreach ($keys as $key) {
        ReviewRequestOptout::factory()->create(['email_key' => $key]);
    }

    app(ReviewRequests::class)->setCustomerChoice($customer->fresh(), true);

    expect(ReviewRequestOptout::query()->pluck('email_key')->all())->toBe([$keys[3]]);
});

it('keeps the refusals under contacts the account has not proved (D-258)', function (): void {
    $customer = makeCustomer(['email' => 'anna@example.com', 'phone' => '+79001234567', 'email_verified_at' => null, 'phone_verified_at' => null]);

    foreach ([ReviewKeys::email($customer->email), ReviewKeys::phone($customer->phone)] as $key) {
        ReviewRequestOptout::factory()->create(['email_key' => $key]);
    }

    app(ReviewRequests::class)->setCustomerChoice($customer, true);

    expect(ReviewRequestOptout::query()->count())->toBe(2);
});

it('leaves no refusal behind after off and on under an unverified address (RV-27, D-258)', function (): void {
    reviewsOn(['request_consent' => ReviewRequestConsent::OptOut]);
    $customer = makeCustomer(['email' => 'anna@example.com', 'email_verified_at' => null]);
    $guest = dueOrder($this, 8, ['customer_email' => 'anna@example.com']);

    app(ReviewRequests::class)->setCustomerChoice($customer, false);

    expect(ReviewRequestOptout::query()->count())->toBe(0)
        ->and(app(ReviewRequests::class)->allowed($guest, null))->toBeFalse();

    app(ReviewRequests::class)->setCustomerChoice($customer, true);

    expect(app(ReviewRequests::class)->allowed($guest, null))->toBeTrue();
});
