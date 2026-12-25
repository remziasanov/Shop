<?php

declare(strict_types=1);

use App\Exceptions\CartChangedException;
use App\Exceptions\SalesException;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Livewire\Storefront\AddToCart;
use App\Livewire\Storefront\ReservationForm;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Catalog\AttributeMigrationState;
use App\Services\Orders\OrderService;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

/*
 * R1: a bundle card is never sold the way an ordinary product is.
 */

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function storedMark(): mixed
{
    return json_decode((string) DB::table('settings')->where('group', 'catalog')->where('name', 'bundles_used_at')->value('payload'), true);
}

/** The mark as if it had been lost: the row is empty and nothing is cached. */
function loseMark(): void
{
    DB::table('settings')->where('group', 'catalog')->where('name', 'bundles_used_at')->update(['payload' => 'null']);
    Cache::flush();
    app(CatalogSettings::class)->refresh();
    app()->forgetScopedInstances();
}

function failClosedCart(Product $product): Cart
{
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($product->refresh())->create(['cart_id' => $cart->id]);

    return $cart;
}

/** @return array<string, array{Closure}> */
dataset('not sellable', [
    'the mark is lost' => [fn () => loseMark()],
    'the switch is off' => [fn () => bundlesOn(['bundles_enabled' => false])],
    'both' => [function (): void {
        bundlesOn(['bundles_enabled' => false]);
        loseMark();
    }],
]);

it('refuses checkout, reservation and the cart', function (Closure $break): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $cart = failClosedCart($bundle);
    $empty = Cart::factory()->create();
    $break();
    $bundle->refresh();

    expect(fn () => app(OrderService::class)->createFromCart($cart, checkoutData()))->toThrow(CartChangedException::class)
        ->and(fn () => app(OrderService::class)->createReservation($bundle, reservationData()))->toThrow(SalesException::class)
        ->and(fn () => app(CartService::class)->add($empty, $bundle))->toThrow(SalesException::class)
        ->and(app(CartService::class)->summary(failClosedCart($bundle))->lines[0]->unavailable)->toBeTrue()
        ->and(Order::query()->count())->toBe(0)
        ->and($turka->refresh()->stock_qty)->toBe(5)
        ->and($turka->reserved_qty)->toBe(0);
})->with('not sellable');

it('ignores forged storefront calls with a bundle id (BT forged payloads)', function (Closure $break): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $break();

    Livewire::test(AddToCart::class, ['productId' => $bundle->id])->set('qty', 2)->call('add')->assertHasErrors('cart');
    $form = Livewire::test(ReservationForm::class, ['productId' => $bundle->id])
        ->set('name', 'Иван Тестов')->set('phone', '8 (900) 123-45-67')->set('consent', true);
    $this->travel(1)->minutes();
    $form->call('submit');

    expect(CartItem::query()->count())->toBe(0)
        ->and(Order::query()->count())->toBe(0)
        ->and($turka->refresh()->reserved_qty)->toBe(0);
})->with('not sellable');

it('restores a lost mark from the command and sells again', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    loseMark();

    $this->artisan('shop:bundles')->assertSuccessful();

    expect(storedMark())->not->toBeNull();
    $order = app(OrderService::class)->createFromCart(failClosedCart($bundle), checkoutData());
    expect($order->items->first()->is_bundle)->toBeTrue();
});

it('restores the mark with the switch off too, so that the lists hide the bundles again', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    bundlesOn(['bundles_enabled' => false]);
    loseMark();

    $this->artisan('shop:bundles')->assertSuccessful();

    expect(storedMark())->not->toBeNull()
        ->and(Product::query()->active()->whereKey($bundle->id)->exists())->toBeFalse();
});

it('keeps the mark when a stale attribute migration finishes', function (): void {
    // The worker's copy of the settings is read before the first bundle exists.
    $state = app(AttributeMigrationState::class);
    expect(app(CatalogSettings::class)->bundles_used_at)->toBeNull();
    DB::table('settings')->where('group', 'catalog')->where('name', 'bundles_used_at')->update(['payload' => '"2026-12-25T10:00:00+00:00"']);

    $state->finish();

    expect(storedMark())->toBe('2026-12-25T10:00:00+00:00')
        ->and(app(CatalogSettings::class)->attributes_migrated_at)->not->toBeNull();
});

it('writes the mark with the first bundle and drops it with a rollback', function (): void {
    bundlesOn();
    $spoon = sellable();

    try {
        DB::transaction(function () use ($spoon): void {
            makeBundle([[$spoon, 2]]);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect(storedMark())->toBeNull()->and(app(CatalogSettings::class)->bundles_used_at)->toBeNull();

    makeBundle([[$spoon, 2]]);

    expect(storedMark())->not->toBeNull()->and(app(CatalogSettings::class)->bundles_used_at)->not->toBeNull();
});

it('reports a failed cache refresh without failing the committed operation (R3)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    Exceptions::fake();
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'distinct') && str_contains($query->sql, 'bundle_items')) {
            throw new RuntimeException('cache refresh failed');
        }
    });

    $order = app(OrderService::class)->createFromCart(failClosedCart($bundle), checkoutData());

    expect($order->exists)->toBeTrue()->and($turka->refresh()->stock_qty)->toBe(4);
    Exceptions::assertReported(RuntimeException::class);
});

it('does not let the browser call the type check of the create page (R9)', function (): void {
    expect((new ReflectionMethod(CreateProduct::class, 'creatingBundle'))->isPublic())->toBeFalse();
});

it('keeps the marks written while the settings page was open (N1)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    // The page reads the settings before either mark exists.
    $page = Livewire::test(ManageCatalogSettings::class);
    expect(app(CatalogSettings::class)->bundles_used_at)->toBeNull();

    foreach (['bundles_used_at', 'attributes_migrated_at'] as $name) {
        DB::table('settings')->where('group', 'catalog')->where('name', $name)->update(['payload' => '"2026-12-25T10:00:00+00:00"']);
    }

    $page->set('data.bundle_max_items', 12)->call('save')->assertHasNoFormErrors();

    $stored = DB::table('settings')->where('group', 'catalog')->pluck('payload', 'name');
    expect(json_decode((string) $stored['bundles_used_at']))->toBe('2026-12-25T10:00:00+00:00')
        ->and(json_decode((string) $stored['attributes_migrated_at']))->toBe('2026-12-25T10:00:00+00:00')
        ->and(json_decode((string) $stored['bundle_max_items']))->toBe(12);
});

it('leaves bundles out of the lists while the switch is on and the mark is lost (N3)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $listed = fn (): array => Product::query()->active()->whereKey([$bundle->id, $turka->id])->orderBy('id')->pluck('id')->all();

    expect($listed())->toContain($bundle->id);
    loseMark();

    expect($listed())->toBe([$turka->id]);
});
