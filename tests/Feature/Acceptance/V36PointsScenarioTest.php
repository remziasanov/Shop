<?php

declare(strict_types=1);

use App\Enums\CustomerNotificationType;
use App\Enums\LoyaltyOperation;
use App\Enums\OrderStatus;
use App\Exceptions\CartChangedException;
use App\Exceptions\LoyaltyException;
use App\Jobs\SendPointsExpiryReminder;
use App\Mail\PointsExpiringMail;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerNotification;
use App\Models\LoyaltyLot;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Loyalty\LoyaltyAdjustments;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Support\OrderDiscountLines;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Scenario 50, the points part (NF-158): accrual, waiting, spending, return, debt, a manual order, cancellation, expiry
 * and the reminder. «Приведи друга» belongs to part 3.
 */
beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    returnsOn();
});

it('runs the points scenario from accrual to debt', function (): void {
    $admin = returnAdmin();
    pointsOn();
    $retail = CustomerGroup::retail();
    $wholesale = CustomerGroup::factory()->create(['loyalty_multiplier' => '0']);
    $regular = CustomerGroup::factory()->create(['loyalty_multiplier' => '2']);
    $anna = Customer::factory()->create(['customer_group_id' => $retail->id]);
    $code = PromoCode::factory()->fixed('400.00')->create(['code' => 'MINUS400']);

    // Goods 4 000, promo −400, delivery 300: 3 900; on completion 5 % of 3 600 = 180.
    $cart = cartWith(sellable(['name' => 'Куртка', 'base_price' => '4000.00']));
    $cart->forceFill(['promo_code' => $code->code, 'promo_applied_manually' => true])->save();
    $first = buy($anna, $cart, 0, ['deliveryKey' => courierKey(), 'address' => 'г. Тестоград']);
    expect($first->total)->toBe('3900.00');
    completeOrder($first, $admin);
    expect($first->refresh()->points_accrued)->toBe(180)
        ->and(pointsAccount($anna)->pending)->toBe(180)->and(pointsAccount($anna)->balance)->toBe(0)
        ->and(CustomerNotification::query()->where('customer_id', $anna->id)->where('body', 'like', '%180 баллов%')->exists())->toBeTrue();

    // A double of the group multiplier; nothing for a group with 0 and for a guest.
    foreach ([[$regular, 360], [$wholesale, 0]] as [$group, $expected]) {
        $buyer = Customer::factory()->create(['customer_group_id' => $group->id]);
        $order = completeOrder(buy($buyer, cartWith(sellable(['base_price' => '3600.00']))), $admin);
        expect($order->points_accrued)->toBe($expected);
    }
    auth('customer')->logout();
    app(ViewerContext::class)->beginRequest();
    $guest = app(OrderService::class)->createFromCart(cartWith(sellable(['base_price' => '3600.00'])), checkoutData());
    expect(completeOrder($guest, $admin)->points_accrued)->toBe(0);

    // Waiting points cannot be spent.
    expect(fn () => buy($anna, cartWith(sellable()), 100, ['shownPoints' => 100]))->toThrow(CartChangedException::class);

    // 14 days later the checkout brings the account in order without the command.
    $this->travel(15)->days();
    $cart = cartWith(sellable(['name' => 'Кофе', 'base_price' => '1500.00']), sellable(['name' => 'Чай', 'base_price' => '500.00']));
    $second = buy($anna, $cart, 10000, ['deliveryKey' => courierKey(), 'address' => 'г. Тестоград', 'shownPoints' => 180]);
    expect($second->points_discount)->toBe('180.00')->and($second->total)->toBe('2120.00')
        ->and($second->points_held)->toBe(180)
        ->and($second->items->pluck('points_discount')->all())->toBe(['135.00', '45.00'])
        ->and(collect(OrderDiscountLines::for($second))->contains(fn (array $line): bool => $line['label'] === __('loyalty.order.paid')))->toBeTrue()
        ->and($cart->refresh()->points_to_spend)->toBeNull()
        ->and(pointsAccount($anna)->balance)->toBe(0);
    expectSoundPoints($anna);

    completeOrder($second, $admin);
    expect($second->refresh()->points_accrued)->toBe(91)->and(pointsAccount($anna)->pending)->toBe(91);

    // Returning the tea: 455 ₽ in money, 45 points back, 22 revoked.
    // The second line.
    $return = returned($second, [1 => 1], [], $admin);
    expect($return->refund_amount)->toBe('455.00')->and($return->points_restored)->toBe(45)->and($return->points_revoked)->toBe(22)
        ->and(pointsAccount($anna)->balance)->toBe(45)->and(pointsAccount($anna)->pending)->toBe(69)
        ->and($second->refresh()->points_held)->toBe(135)->and($second->points_accrued)->toBe(69);
    expectSoundPoints($anna);

    // The first order returned in full: 180 taken back, 45 from the available ones, 135 as debt.
    $full = returned($first, [0 => 1], [], $admin);
    expect($full->refund_amount)->toBe('3600.00')->and($full->points_revoked)->toBe(180)
        ->and(pointsAccount($anna)->balance)->toBe(0)->and(pointsAccount($anna)->debt)->toBe(135)
        ->and($first->refresh()->points_accrued)->toBe(0);
    expectSoundPoints($anna);
    expect(fn () => buy($anna, cartWith(sellable()), 10, ['shownPoints' => 10]))->toThrow(CartChangedException::class);

    // The 69 waiting points become available: debt 66.
    $this->travel(15)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect(pointsAccount($anna)->debt)->toBe(66)->and(pointsAccount($anna)->balance)->toBe(0)->and(pointsAccount($anna)->pending)->toBe(0);
    expectSoundPoints($anna);

    // The administrator forgives the debt.
    app(LoyaltyAdjustments::class)->adjust($admin, $anna->id, 66, 'Простили');
    expect(pointsAccount($anna)->debt)->toBe(0)->and(pointsAccount($anna)->balance)->toBe(0)
        ->and(AdminAuditEntry::query()->where('action', 'loyalty.adjusted')->count())->toBe(1);
    expectSoundPoints($anna);
});

it('lets a manager spend points in a manual order but not add them; cancellation returns them to the lot (LP-17, LP-18, LP-30)', function (): void {
    pointsOn();
    manualOrders();
    $manager = User::factory()->manager()->create();
    $anna = Customer::factory()->create();
    givePoints($anna, 300);
    $lot = LoyaltyLot::query()->sole();

    $data = manualData([manualItem(sellable(['base_price' => '1000.00', 'name' => 'Чашка']), 1)])->with(['customerId' => $anna->id, 'points' => 100]);
    $order = app(OrderEditor::class)->createManual($data, $manager);

    expect($order->points_discount)->toBe('100.00')->and($order->total)->toBe('900.00')
        ->and(pointsAccount($anna)->balance)->toBe(200)
        ->and(CustomerNotification::query()->where('customer_id', $anna->id)->where('type', CustomerNotificationType::LoyaltyPoints->value)->where('body', 'like', '%100 баллов%')->exists())->toBeTrue();
    expect(fn () => app(LoyaltyAdjustments::class)->adjust($manager, $anna->id, 10, 'Нет'))->toThrow(AuthorizationException::class);
    // More than the limit is refused and nothing is created.
    expect(fn () => app(OrderEditor::class)->createManual($data->with(['uuid' => (string) Str::uuid(), 'points' => 900]), $manager))
        ->toThrow(LoyaltyException::class);

    // The lot lapses; cancellation revives it for 14 days, once.
    $this->travel(400)->days();
    app(OrderService::class)->changeStatus($order->refresh(), OrderStatus::Cancelled, User::factory()->admin()->create());
    $lot->refresh();
    expect($order->refresh()->points_held)->toBe(0)->and($order->points_discount)->toBe('100.00')
        ->and($lot->closed_at)->toBeNull()->and($lot->remaining)->toBe(100)
        ->and($lot->expires_at->format('Y-m-d'))->toBe(now()->addDays(14)->format('Y-m-d'))
        ->and(pointsAccount($anna)->balance)->toBe(100);
    expectSoundPoints($anna);
});

it('burns expired lots and reminds once, not those who switched the notices off (LP-25, LP-26)', function (): void {
    pointsOn(['points_expiry_reminder' => true, 'points_expiry_days' => 30]);
    Queue::fake();
    $this->travelTo(now()->setTime(11, 0));
    $anna = Customer::factory()->create();
    $quiet = Customer::factory()->create(['loyalty_notices' => false]);
    givePoints($anna, 120);
    givePoints($quiet, 120);

    $this->travel(20)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    $this->artisan('shop:loyalty')->assertSuccessful();
    Queue::assertPushed(SendPointsExpiryReminder::class, 1);
    Queue::assertPushed(fn (SendPointsExpiryReminder $job): bool => $job->customerId === $anna->id);

    Mail::fake();
    app()->call([new SendPointsExpiryReminder($anna->id), 'handle']);
    Mail::assertSent(PointsExpiringMail::class, function (PointsExpiringMail $mail): bool {
        $html = $mail->render();

        return str_contains($html, 'сгорят') && str_contains($html, '/account/bonuses');
    });

    $this->travel(20)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect(pointsAccount($anna)->balance)->toBe(0)
        ->and(LoyaltyTransaction::query()->where('customer_id', $anna->id)->where('kind', LoyaltyOperation::Expire->value)->sum('points'))->toEqual(-120)
        ->and(CustomerNotification::query()->where('customer_id', $anna->id)->where('title', __('loyalty.notice.burned_title'))->exists())->toBeTrue();
    expectSoundPoints($anna, $quiet);
});
