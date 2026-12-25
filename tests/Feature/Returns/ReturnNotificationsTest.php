<?php

declare(strict_types=1);

use App\Enums\CustomerNotificationType;
use App\Enums\TelegramMessageKind;
use App\Jobs\SendCustomerTelegramMessage;
use App\Jobs\SendOrderReturnMail;
use App\Mail\OrderReturnCustomerMail;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Services\Returns\ReturnService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/payments.php';

/** A completed order of a customer with Telegram connected. */
function returnNotifiedOrder(): Order
{
    $customer = Customer::factory()->create();
    TelegramAccount::factory()->create(['customer_id' => $customer->id, 'chat_started_at' => now()]);
    $order = soldOrder([[sellable(['name' => 'Кружка']), 2, '100.00']]);
    $order->forceFill(['customer_id' => $customer->id, 'customer_email' => 'buyer@example.com', 'customer_name' => '[x](https://evil.test) Анна'])->save();

    return $order;
}

function returnAnnounced(Order $order, bool $notify, string $comment = 'Секретная причина'): OrderReturn
{
    $admin = returnAdmin();
    $draft = draftReturn($order->refresh(), [0 => 1], ['reason' => 'other', 'reason_comment' => $comment], $admin);

    return postReturn($draft, $admin, notify: $notify);
}

beforeEach(function (): void {
    connectTelegramBot(['notify_order_returned' => true]);
    returnsOn(['returns_notify_customer' => true, 'returns_money_text' => 'Деньги вернём на карту']);
});

it('sends nothing unless the setting is on and the box is ticked (RT-19)', function (bool $setting, bool $ticked): void {
    Queue::fake([SendOrderReturnMail::class, SendCustomerTelegramMessage::class]);
    warehouse(['returns_notify_customer' => $setting]);

    returnAnnounced(returnNotifiedOrder(), $ticked);

    Queue::assertNothingPushed();
    expect(CustomerNotification::query()->where('type', CustomerNotificationType::OrderReturn->value)->count())->toBe(0)
        ->and(TelegramMessage::query()->where('kind', TelegramMessageKind::OrderReturned->value)->count())->toBe(0);
})->with([[false, true], [true, false]]);

it('sends the mail, the cabinet notice and the Telegram message once, without the reason (RT-19)', function (): void {
    Queue::fake([SendOrderReturnMail::class, SendCustomerTelegramMessage::class]);
    $order = returnNotifiedOrder();

    $return = returnAnnounced($order, true);

    Queue::assertPushed(SendOrderReturnMail::class, 1);
    Queue::assertPushed(SendCustomerTelegramMessage::class, 1);
    $notice = CustomerNotification::query()->where('type', CustomerNotificationType::OrderReturn->value)->sole();
    $message = null;
    Queue::assertPushed(SendCustomerTelegramMessage::class, function (SendCustomerTelegramMessage $job) use (&$message): bool {
        $message = $job->text;

        return true;
    });

    expect($notice->body)->toContain($return->number)->not->toContain('Секретная')
        ->and($message)->toContain($return->number, 'Кружка', 'Деньги вернём на карту', __('payments.not_receipt'))->not->toContain('Секретная');

    // Cancelling sends nothing.
    app(ReturnService::class)->cancel($return->id, 'x', $return->version, returnAdmin());
    Queue::assertPushed(SendOrderReturnMail::class, 1);
    Queue::assertPushed(SendCustomerTelegramMessage::class, 1);
});

it('keeps the Telegram event off until its own switch is on (TN-02)', function (): void {
    Queue::fake([SendCustomerTelegramMessage::class]);
    connectTelegramBot(['notify_order_returned' => false]);

    returnAnnounced(returnNotifiedOrder(), true);

    Queue::assertNothingPushed();
});

it('renders the e-mail with escaped names and «not a cash receipt», without the reason (RT-19)', function (): void {
    Mail::fake();
    $order = returnNotifiedOrder();
    $return = returnAnnounced($order, true);

    Mail::assertSent(OrderReturnCustomerMail::class, function (OrderReturnCustomerMail $mail): bool {
        $html = $mail->render();

        return str_contains($html, __('payments.not_receipt')) && str_contains($html, 'Деньги вернём на карту')
            && ! str_contains($html, 'href="https://evil.test') && ! str_contains($html, 'Секретная');
    });
    expect($return->number)->toStartWith('ВЗ-');
});
