<?php

declare(strict_types=1);

use App\Livewire\Storefront\QuickOrder;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Settings\Stage36Functions;
use Livewire\Livewire;

/*
 * QO-01, QO-06: the switch, who may open the page and where the links are.
 */

beforeEach(function (): void {
    $this->customer = Customer::factory()->create();
});

it('answers 404 and shows no link while it is off (QO-01, NF-173)', function (): void {
    $this->get('/quick-order')->assertNotFound();
    $this->post('/quick-order/file')->assertNotFound();
    $this->get('/quick-order/sample')->assertNotFound();
    signInCustomer($this, $this->customer);

    foreach (['/', '/cart', '/account'] as $url) {
        $this->get($url)->assertOk()->assertDontSee('quick-order')->assertDontSee('Быстрый заказ');
    }

    $this->get('/robots.txt')->assertDontSee('/quick-order');
    Livewire::test(QuickOrder::class)->assertStatus(404);
});

it('can be switched on in the settings', function (): void {
    expect(app(Stage36Functions::class)->isAvailable('quick_order_enabled'))->toBeTrue();
});

it('is open to signed-in customers, not to guests by default (QO-01)', function (): void {
    quickOrderOn();

    $this->get('/quick-order')->assertNotFound();
    $this->get('/cart')->assertDontSee('data-quick-order-link', false);

    signInCustomer($this, $this->customer);
    $this->get('/quick-order')->assertOk()->assertSee('data-quick-order-file', false)->assertSee('noindex', false)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->get('/cart')->assertSee('data-quick-order-link', false);
    $this->get('/account')->assertSee('data-quick-order-link', false);
    $this->get('/')->assertDontSee('data-quick-order-header', false);
});

it('opens to guests with the separate setting and keeps robots out (QO-01, QO-06)', function (): void {
    quickOrderOn(['quick_order_guests' => true]);

    $this->get('/quick-order')->assertOk();
    $this->get('/cart')->assertSee('data-quick-order-link', false);
    $this->get('/robots.txt')->assertSee('Disallow: /quick-order');
});

it('is limited to the chosen groups: others get the same 404 and no link (QO-01)', function (): void {
    $group = CustomerGroup::factory()->create();
    quickOrderOn(['quick_order_groups' => [$group->id], 'quick_order_in_header' => true]);
    signInCustomer($this, $this->customer);

    $this->get('/quick-order')->assertNotFound();
    $this->get('/')->assertDontSee('data-quick-order-header', false);

    $this->customer->forceFill(['customer_group_id' => $group->id])->save();
    app('auth')->forgetGuards();
    signInCustomer($this, $this->customer);

    $this->get('/quick-order')->assertOk();
    $this->get('/')->assertSee('data-quick-order-header', false);
});

it('closes the Livewire component too, on every request (QO-01)', function (): void {
    quickOrderOn();
    quickCustomer();
    $component = Livewire::test(QuickOrder::class)->assertOk();
    quickOrderOn(['quick_order_enabled' => false]);

    $component->set('list', 'X 1')->call('parse')->assertStatus(404);
});

it('shows the staff preview of a group the page but adds nothing (CG-18)', function (): void {
    quickOrderOn();
    $product = sellable(['sku' => 'PV-1']);
    $this->actingAs(User::factory()->admin()->create());
    $group = CustomerGroup::factory()->create();
    app()->rebinding('request', fn ($app, $request) => $request->setLaravelSession($app['session.store']));
    request()->setLaravelSession(app('session.store'));
    session([ViewerContext::PREVIEW_KEY => $group->id]);
    app(ViewerContext::class)->beginRequest();

    quickAdd(quickParsed($product->sku))->assertHasErrors('cart');
    expect(CartItem::query()->count())->toBe(0);
});
