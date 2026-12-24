<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';

use App\Enums\CustomerNotificationType;
use App\Enums\CustomerTelegramEvent;
use App\Enums\TelegramMessageKind;
use App\Jobs\SendOrderPaymentMail;
use App\Mail\OrderPaymentCustomerMail;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Services\Orders\PaymentData;
use App\Services\Telegram\CustomerTelegramPreferences;
use App\Settings\TelegramSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    payments();
    config(['app.url' => 'https://shop.example.com']);
    connectTelegramBot(['notify_payment_changed' => true]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
    Mail::fake();
});

/** An order of a customer with an e-mail and a started Telegram chat. */
function payerOrder(): Order
{
    $customer = Customer::factory()->create();
    TelegramAccount::factory()->chatStarted()->create()->forceFill(['customer_id' => $customer->id])->save();
    $order = paidOrder('1000.00', ['customer_email' => 'buyer@example.com']);
    $order->forceFill(['customer_id' => $customer->id])->save();

    return $order->refresh();
}

function payNotified(Order $order, int $rubles, bool $notify = true): void
{
    ledger()->recordPayment($order->id, (int) $order->refresh()->version, new PaymentData($rubles * 100, notify: $notify), editAdmin());
}

it('tells nothing while the events are off or the box is not ticked (PS-07)', function (): void {
    $order = payerOrder();
    payNotified($order, 100);
    payments(['payment_notify_partial' => true]);
    payNotified($order, 100, notify: false);

    Mail::assertNothingSent();
    expect(CustomerNotification::query()->count())->toBe(0)->and(TelegramMessage::query()->count())->toBe(0);
});

it('tells a part payment, the full payment and a refund once per operation through every channel (PS-07)', function (string $event, string $setting): void {
    payments([$setting => true]);
    $order = payerOrder();

    if ($event === 'refund') {
        pay($order, 1000);
        ledger()->refund($order->id, (int) $order->refresh()->version, new PaymentData(30_000, comment: 'Брак', notify: true), editAdmin());
    } else {
        payNotified($order, $event === 'paid' ? 1000 : 300);
    }

    Mail::assertSent(OrderPaymentCustomerMail::class, 1);
    Mail::assertSent(OrderPaymentCustomerMail::class, function (OrderPaymentCustomerMail $mail) use ($event): bool {
        $mail->assertSeeInHtml(__('payments.not_receipt'));
        $mail->assertSeeInHtml($event === 'refund' ? 'возврат' : 'Мы получили оплату', false);

        return $mail->hasTo('buyer@example.com');
    });

    $notice = CustomerNotification::query()->where('type', CustomerNotificationType::OrderPayment->value)->get();
    expect($notice)->toHaveCount(1)->and($notice[0]->body)->toContain('не является кассовым чеком');

    $messages = TelegramMessage::query()->where('kind', TelegramMessageKind::PaymentChanged->value)->get();
    expect($messages)->toHaveCount(1);
    $sent = Http::recorded(fn ($request): bool => str_contains((string) $request->url(), '/sendMessage'))->first()[0]->data();
    expect($sent['text'])->toContain('не является кассовым чеком')->not->toContain('Брак');
})->with([
    'part' => ['partial', 'payment_notify_partial'],
    'full' => ['paid', 'payment_notify_paid'],
    'refund' => ['refund', 'payment_notify_refund'],
]);

it('sends nothing for a void (PS-07)', function (): void {
    payments(['payment_notify_paid' => true, 'payment_notify_partial' => true, 'payment_notify_refund' => true]);
    $order = payerOrder();
    $payment = pay($order, 300);
    voidOf($order, $payment);

    Mail::assertNothingSent();
    expect(CustomerNotification::query()->count())->toBe(0)->and(TelegramMessage::query()->count())->toBe(0);
});

it('queues the mail after commit', function (): void {
    payments(['payment_notify_paid' => true]);
    Queue::fake([SendOrderPaymentMail::class]);
    payNotified(payerOrder(), 1000);

    Queue::assertPushed(SendOrderPaymentMail::class, fn (SendOrderPaymentMail $job): bool => $job->amount === 100_000 && $job->paid === 100_000 && ! $job->refund);
});

it('keeps the Telegram event off by default and hidden while marks are off (PS-07, NF-81)', function (): void {
    $settings = app(TelegramSettings::class);
    $settings->notify_payment_changed = false;
    $settings->save();
    payments(['payment_notify_paid' => true]);
    payNotified(payerOrder(), 1000);
    expect(TelegramMessage::query()->count())->toBe(0);

    connectTelegramBot(['notify_payment_changed' => true]);
    expect(app(CustomerTelegramPreferences::class)->switchable())->toContain(CustomerTelegramEvent::PaymentChanged);
    payments(['payments_enabled' => false]);
    expect(app(CustomerTelegramPreferences::class)->switchable())->not->toContain(CustomerTelegramEvent::PaymentChanged);
});
