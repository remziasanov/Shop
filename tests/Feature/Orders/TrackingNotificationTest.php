<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/tracking.php';
require_once __DIR__.'/../../Support/telegram_staff.php';

use App\Enums\CustomerNotificationType;
use App\Enums\OrderStatus;
use App\Enums\StaffOrderAction;
use App\Enums\TelegramMessageKind;
use App\Jobs\SendOrderPaymentMail;
use App\Jobs\SendOrderTrackingMail;
use App\Mail\OrderPaymentCustomerMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Mail\OrderTrackingCustomerMail;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Services\Orders\OrderTimeline;
use App\Services\Orders\TrackingData;
use App\Services\Telegram\Staff\StaffOrderActions;
use App\Settings\NotificationSettings;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    config(['app.url' => 'https://shop.example.com']);
    staffBot();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
    Mail::fake();
});

function shipmentOrder(): Order
{
    $customer = Customer::factory()->create();
    TelegramAccount::factory()->chatStarted()->create()->forceFill(['customer_id' => $customer->id])->save();
    $order = confirmedOrder(['customer_email' => 'buyer@example.com']);
    $order->forceFill(['customer_id' => $customer->id])->save();
    Mail::fake();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    return $order->refresh();
}

it('sends no «Отправлен» mail or cabinet notice while tracking is off or the setting is off (TR-01, TR-06)', function (): void {
    ship(shipmentOrder());
    tracking(['tracking_notify_shipped' => false]);
    ship(shipmentOrder(), cdek());

    Mail::assertNotSent(OrderStatusChangedCustomerMail::class);
    expect(CustomerNotification::query()->where('type', CustomerNotificationType::OrderStatus->value)->where('body', 'like', '%Отправлен%')->count())->toBe(0);
});

it('mails «Отправлен» with the service, number and escaped link, and adds them to Telegram and the cabinet (TR-06)', function (): void {
    tracking();
    $order = ship(shipmentOrder(), cdek('AB-12345'));
    $url = 'https://www.cdek.ru/ru/tracking?order_id=AB-12345';

    Mail::assertSent(OrderStatusChangedCustomerMail::class, function (OrderStatusChangedCustomerMail $mail) use ($url): bool {
        $mail->assertSeeInHtml('AB-12345')->assertSeeInHtml('СДЭК')->assertSeeInHtml(__('order_desk.tracking.follow'));
        $mail->assertSeeInHtml('href="'.$url.'"', false);
        $mail->assertSeeInHtml('rel="noopener noreferrer nofollow"', false);

        return true;
    });

    $sent = Http::recorded(fn ($request): bool => str_contains((string) $request->url(), '/sendMessage'))->last()[0]->data();
    expect($sent['text'])->toContain('AB-12345')->toContain('СДЭК')
        ->and(array_column(array_merge(...$sent['reply_markup']['inline_keyboard']), 'url'))->toContain($url);

    $notice = CustomerNotification::query()->where('type', CustomerNotificationType::OrderStatus->value)->latest('id')->firstOrFail();
    expect($notice->body)->toContain('AB-12345')->toContain($url);
});

it('keeps the shop switch of status mails (TR-06)', function (): void {
    tracking();
    $settings = app(NotificationSettings::class);
    $settings->notify_customer_status = false;
    $settings->save();

    ship(shipmentOrder(), cdek());

    Mail::assertNotSent(OrderStatusChangedCustomerMail::class);
});

it('sends one «Трек-номер отправления» per number entered after shipping, only when ticked (TR-06)', function (): void {
    tracking();
    $order = shipmentOrder();
    setTracking($order, cdek('EARLY111'), notify: true);
    Mail::assertNotSent(OrderTrackingCustomerMail::class);

    ship($order);
    Mail::fake();

    setTracking($order, cdek('LATE2222'));
    Mail::assertNotSent(OrderTrackingCustomerMail::class);

    setTracking($order, cdek('LATE3333'), notify: true);
    setTracking($order, cdek('LATE3333'), notify: true);

    Mail::assertSent(OrderTrackingCustomerMail::class, 1);
    Mail::assertSent(OrderTrackingCustomerMail::class, fn (OrderTrackingCustomerMail $mail): bool => (bool) $mail->assertSeeInHtml('LATE3333'));
    expect(TelegramMessage::query()->where('kind', TelegramMessageKind::TrackingUpdated->value)->count())->toBe(1)
        ->and(CustomerNotification::query()->where('type', CustomerNotificationType::OrderTracking->value)->count())->toBe(1);
});

it('puts the address into the plain-text part of both mails (TR-03)', function (string $mail): void {
    tracking();
    $order = ship(shipmentOrder(), new TrackingData('yandex', 'YD123456', 'https://d.example/t?a_b=1&c=2'));
    $mailable = $mail === 'status' ? new OrderStatusChangedCustomerMail($order, OrderStatus::Shipped) : new OrderTrackingCustomerMail($order);

    // The array transport keeps the message as it would be sent, the text part with the escapes removed.
    Mail::swap(app()->make(MailManager::class, ['app' => app()]));
    $sent = Mail::mailer('array')->to('buyer@example.com')->send($mailable);

    expect($sent?->getOriginalMessage()->getTextBody())->toContain('https://d.example/t?a_b=1&c=2');
})->with(['status', 'tracking']);

it('mails one number once, also after A, B and A again (TR-06)', function (): void {
    tracking();
    $order = ship(shipmentOrder(), cdek('FIRST111'));
    Mail::fake();

    foreach (['AAAA1111', 'BBBB2222', 'AAAA1111'] as $number) {
        setTracking($order, cdek($number), notify: true);
    }

    Mail::assertSent(OrderTrackingCustomerMail::class, 2);
    $titles = collect(app(OrderTimeline::class)->for($order->refresh()))->flatMap(fn (array $entry): array => array_column($entry['rows'], 'title'));
    expect(OrderChange::query()->where('field', SendOrderTrackingMail::MARK_FIELD)->count())->toBe(2)
        ->and($titles->filter(fn (string $title): bool => str_contains($title, SendOrderTrackingMail::MARK_FIELD)))->toBeEmpty();
});

it('keeps the mark of a sent mail out of the change log of the order, not out of the table (TR-06)', function (): void {
    tracking();
    $order = ship(shipmentOrder(), cdek('FIRST111'));
    Mail::fake();
    setTracking($order, cdek('AAAA1111'), notify: true);

    expect(OrderChange::query()->where('order_id', $order->id)->where('field', SendOrderTrackingMail::MARK_FIELD)->count())->toBe(1)
        ->and($order->editLog()->pluck('field')->all())->not->toBeEmpty()->not->toContain(SendOrderTrackingMail::MARK_FIELD)
        ->and($order->load('editLog')->editLog->pluck('field')->all())->not->toContain(SendOrderTrackingMail::MARK_FIELD);
});

it('sends no queued mail after its switch was turned off (PS-07, TR-06)', function (): void {
    tracking();
    payments(['payment_notify_paid' => true]);
    $order = ship(shipmentOrder(), cdek('AAAA1111'));
    Mail::fake();
    $tracking = new SendOrderTrackingMail($order->id, 'AAAA1111');
    $payment = new SendOrderPaymentMail($order->id, false, 100, 100_000, 100_000);

    payments(['payments_enabled' => false]);
    desk(['tracking_enabled' => false]);
    app()->call([$tracking, 'handle']);
    app()->call([$payment, 'handle']);
    payments(['payment_notify_paid' => false]);
    app()->call([$payment, 'handle']);
    Mail::assertNothingSent();

    desk(['tracking_enabled' => true]);
    payments(['payment_notify_paid' => true]);
    app()->call([$tracking, 'handle']);
    app()->call([$payment, 'handle']);
    Mail::assertSent(OrderTrackingCustomerMail::class, 1);
    Mail::assertSent(OrderPaymentCustomerMail::class, 1);
});

it('escapes a typed address in the mail and the cabinet (TR-03)', function (): void {
    tracking();
    $order = ship(shipmentOrder(), new TrackingData('yandex', 'YD123456', 'https://d.example/t?a=1&b=2'));

    Mail::assertSent(OrderStatusChangedCustomerMail::class, function (OrderStatusChangedCustomerMail $mail): bool {
        $mail->assertSeeInHtml('href="https://d.example/t?a=1&amp;b=2"', false);

        return true;
    });

    signInCustomer($this, Customer::query()->findOrFail($order->customer_id));
    $this->get(route('customer.orders.show', $order->uuid))->assertSee('href="https://d.example/t?a=1&amp;b=2"', false);
});

it('shows the cabinet block only while on and a number is entered (TR-07)', function (): void {
    $order = shipmentOrder();
    signInCustomer($this, Customer::query()->findOrFail($order->customer_id));
    $order->forceFill(['shipping_carrier' => 'cdek', 'shipping_carrier_name' => 'СДЭК', 'tracking_number' => 'AB123456'])->save();
    $url = route('customer.orders.show', $order->uuid);

    $this->get($url)->assertDontSee('data-order-tracking', false);

    tracking();
    $this->get($url)->assertSee('data-order-tracking', false)->assertSee('AB123456')->assertSee('data-copy-tracking', false)->assertSee('data-tracking-link', false);
    $this->get(route('order.thanks', $order->uuid))->assertDontSee('data-order-tracking', false);

    $order->forceFill(['tracking_number' => null])->save();
    $this->get($url)->assertDontSee('data-order-tracking', false);
});

it('refuses «Отправлен» in the «Рабочее место» while a number is required (TR-05)', function (): void {
    tracking(['tracking_required' => true]);
    [$user] = linkedStaff();
    $order = confirmedOrder();

    $result = app(StaffOrderActions::class)->perform($user, $order->id, StaffOrderAction::Ship, (int) $order->version, 'workplace');

    expect($result->outcome)->toBe('failed')
        ->and($result->message)->toBe('Укажите трек-номер в админке')
        ->and($order->refresh()->status)->toBe(OrderStatus::Confirmed);
});
