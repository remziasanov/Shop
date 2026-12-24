<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/telegram_staff.php';

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StaffOrderAction;
use App\Enums\StatusChangeSource;
use App\Livewire\Staff\OrderCard;
use App\Models\AdminAuditEntry;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\Orders\OrderService;
use App\Services\Telegram\Staff\StaffOrderActions;
use App\Services\Telegram\Staff\StaffOrderMessage;
use App\Support\Money;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/**
 * PS-09: «Оплачен» in the staff messages and the «Рабочее место».
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    payments(['payment_telegram_button' => true]);
    staffBot();
    fakeTelegramApi();
});

function paidButtons(Order $order): array
{
    $markup = app(StaffOrderMessage::class)->markup($order->refresh()) ?? ['inline_keyboard' => []];

    return array_column(array_merge(...$markup['inline_keyboard']), 'text');
}

function tapPaid(Order $order, ?int $version = null, int $update = 5000): TestResponse
{
    static $counter = 0;
    $order->refresh();

    return telegramWebhook(pressStaffButton($update + ++$counter, 'o:pd:'.$order->id.':'.($version ?? $order->version)));
}

it('shows the button only while it is on, unpaid or partial, with a sum and not cancelled or expired (PS-09)', function (): void {
    $order = paidOrder();
    expect(paidButtons($order))->toContain('Оплачен');

    pay($order, 400);
    expect(paidButtons($order))->toContain('Оплачен');
    pay($order, 600);
    expect(paidButtons($order))->not->toContain('Оплачен');

    $free = Order::factory()->order()->create(['total' => '0.00']);
    $cancelled = paidOrder();
    app(OrderService::class)->changeStatus($cancelled, OrderStatus::Cancelled, editAdmin());
    $inquiry = Order::factory()->inquiry()->create(['total' => '10.00']);
    expect(paidButtons($free))->not->toContain('Оплачен')
        ->and(paidButtons($cancelled))->not->toContain('Оплачен')
        ->and(paidButtons($inquiry))->not->toContain('Оплачен');

    $open = paidOrder();
    payments(['payment_telegram_button' => false]);
    expect(paidButtons($open))->not->toContain('Оплачен');
    payments(['payment_telegram_button' => true, 'payments_enabled' => false]);
    expect(paidButtons($open))->not->toContain('Оплачен');
});

it('marks paid after two taps, writes source telegram and redraws the line (PS-09, TS-04)', function (): void {
    [$user] = linkedStaff(['orders.view', 'orders.payment']);
    $order = paidOrder();

    tapPaid($order)->assertJsonPath('text', __('telegram_staff.toast.confirm_paid', ['amount' => Money::format(100_000)]));
    expect(OrderPayment::query()->count())->toBe(0);
    $armed = telegramCalls()['editMessageText'][0]['reply_markup']['inline_keyboard'];
    expect(array_column(array_merge(...$armed), 'text'))->toContain(__('telegram_staff.action.paid_sure', ['amount' => Money::format(100_000)]));

    tapPaid($order)->assertJsonPath('text', 'Отмечено: оплачен');

    $payment = OrderPayment::query()->sole();
    expect($payment->source)->toBe(StatusChangeSource::Telegram)
        ->and($payment->user_id)->toBe($user->id)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->status)->toBe(OrderStatus::New);

    $edit = collect(telegramCalls()['editMessageText'])->last();
    expect($edit['text'])->toContain('Оплата:')->toContain('оплачен · Иванов')
        ->and(array_column(array_merge(...$edit['reply_markup']['inline_keyboard']), 'text'))->not->toContain('Оплачен');

    $entry = AdminAuditEntry::query()->where('action', AuditAction::OrderPaymentRecorded->value)->sole();
    expect($entry->source)->toBe(StatusChangeSource::Telegram)->and($entry->data['via'])->toBe('chat');
});

it('refuses without orders.payment and a stale button (PS-09, TS-03)', function (): void {
    linkedStaff(['orders.view', 'orders.update']);
    $order = paidOrder();

    tapPaid($order)->assertJsonPath('text', __('telegram_staff.toast.forbidden'));
    expect(OrderPayment::query()->count())->toBe(0);

    [$other] = linkedStaff(['orders.view', 'orders.payment'], 777, 'Петров');
    $stale = (int) $order->refresh()->version;
    pay($order, 100);

    $result = app(StaffOrderActions::class)->perform($other, $order->id, StaffOrderAction::Paid, $stale, 'chat');
    expect($result->outcome)->toBe('stale')->and(OrderPayment::query()->count())->toBe(1);
});

it('has the block and the action in the «Рабочее место» (PS-09, TS-06)', function (): void {
    [$user] = linkedStaff(['orders.view', 'orders.payment']);
    $order = paidOrder();
    $this->withSession(staffSession($user));

    Livewire::test(OrderCard::class, ['orderId' => $order->id])
        ->assertSee(__('payments.title'))
        ->assertSeeHtml('data-action="pd"')
        ->assertDontSeeHtml('data-action="cf"')
        ->call('act', 'pd')
        ->assertSee(__('telegram_staff.action.paid_sure', ['amount' => Money::format(100_000)]))
        ->call('act', 'pd')
        ->assertDontSeeHtml('data-action="pd"');

    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);
});
