<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\Order;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Loyalty\LoyaltyAudit;
use App\Services\Loyalty\LoyaltyLedger;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use App\Services\Sales\CheckoutMethods;
use App\Settings\LoyaltySettings;
use Illuminate\Support\Facades\DB;

/**
 * Switches points on.
 *
 * @param  array<string, mixed>  $values
 */
function pointsOn(array $values = []): LoyaltySettings
{
    $settings = app(LoyaltySettings::class);

    foreach (['points_enabled' => true, ...$values] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/** Puts available points on an account through the ledger (a manual operation). */
function givePoints(Customer $customer, int $points): void
{
    DB::transaction(function () use ($customer, $points): void {
        $ledger = app(LoyaltyLedger::class);
        $book = $ledger->open($customer->id, create: true);
        $ledger->adjust($book, $points, (int) (User::query()->value('id') ?? User::factory()->admin()->create()->id), 'Тест');
        $ledger->save($book);
    });
}

function pointsAccount(Customer $customer): LoyaltyAccount
{
    return LoyaltyAccount::query()->where('customer_id', $customer->id)->firstOrFail();
}

/** The invariants of LP-02 for these accounts and every order. */
function expectSoundPoints(Customer ...$customers): void
{
    $audit = app(LoyaltyAudit::class);

    expect($audit->broken(array_map(fn (Customer $c): int => $c->id, $customers)))->toBe([])
        ->and($audit->all()['broken'])->toBe([]);
}

/** Signs a customer in for the services, as the storefront middleware would. */
function actAsBuyer(Customer $customer): void
{
    test()->actingAs($customer, 'customer');
    app()->forgetScopedInstances();
    app()->rebinding('request', fn ($app, $request) => $request->setLaravelSession($app['session.store']));
    request()->setLaravelSession(app('session.store'));
    app(ViewerContext::class)->actingAs(null);
    app(ViewerContext::class)->beginRequest();
}

/**
 * A checkout of the signed-in customer with `$points` wanted in the cart.
 *
 * @param  array<string, mixed>  $changes  arguments of CheckoutData
 */
function buy(Customer $customer, $cart, int $points = 0, array $changes = []): Order
{
    actAsBuyer($customer);
    Cart::query()->where('customer_id', $customer->id)->whereKeyNot($cart->id)->delete();
    $cart->forceFill(['customer_id' => $customer->id, 'points_to_spend' => $points === 0 ? null : $points])->save();
    $data = checkoutData();
    $data = new CheckoutData(...array_merge(get_object_vars($data), $changes));

    return app(OrderService::class)->createFromCart($cart, $data);
}

/** The key of the paid courier (300 ₽, free from 5 000 ₽). */
function courierKey(): string
{
    return app(CheckoutMethods::class)->deliveries()[1]->key;
}

function completeOrder(Order $order, ?User $staff = null): Order
{
    $staff ??= User::factory()->admin()->create();
    $service = app(OrderService::class);

    foreach ([OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
        $service->changeStatus($order, $status, $staff);
    }

    return $order->refresh()->load('items');
}
