<?php

declare(strict_types=1);

use App\Enums\CompanyGroupSource;
use App\Enums\CompanyPointsMode;
use App\Enums\CompanyRole;
use App\Enums\SalesMode;
use App\Exceptions\CartChangedException;
use App\Exceptions\SalesException;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\CompanyOrderMail;
use App\Mail\NewRequestShopMail;
use App\Models\Cart;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Orders\OrderService;
use App\Services\Pricing\ContractPrices;
use App\Services\Telegram\Staff\StaffOrderNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * CO-05, CO-06, CO-08, CO-11, CP-03: buying as a company.
 */

beforeEach(function (): void {
    $this->withoutVite();
    resetFormGuard();
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    companiesOn();
    $this->wholesale = CustomerGroup::factory()->discount(20)->create(['name' => 'Опт']);
    $this->product = sellable(['name' => 'Лампа', 'slug' => 'lampa', 'base_price' => '1000.00']);
    $this->owner = makeCustomer(['name' => 'Анна', 'customer_group_id' => $this->wholesale->id]);
    $this->buyer = makeCustomer(['name' => 'Борис']);
    $this->company = companyOf($this->owner, ['name' => 'ООО «Ромашка»', 'inn' => '7707083893']);
    $this->member = addMember($this->company, $this->buyer);
});

function buyFor(object $test, ?int $companyId): void
{
    signInCustomer($test, $test->buyer->refresh());
    nextRequest();
    $test->post(route('customer.buying-as'), ['company' => $companyId])->assertSessionDoesntHaveErrors();
}

it('offers «Покупаю как» in the cabinet and at checkout only to companies the role may order for (CO-05)', function (): void {
    $viewed = companyOf(makeCustomer(), ['name' => 'ООО «Только смотрю»']);
    addMember($viewed, $this->buyer, CompanyRole::Viewer);
    signInCustomer($this, $this->buyer->refresh());

    $page = $this->get('/account')->assertOk()->assertSee('data-buying-as', false)->assertSee('Покупаю как')->assertSee('Ромашка')->assertDontSee('Только смотрю');
    expect($page->getContent())->toContain('value="'.$this->company->id.'"');

    $this->post(route('customer.buying-as'), ['company' => $viewed->id])->assertSessionHasErrors('company');
    buyFor($this, $this->company->id);

    expect($this->buyer->refresh()->active_company_id)->toBe($this->company->id);

    $this->post('/cart/add', ['product_id' => $this->product->id, 'qty' => 1]);
    nextRequest();
    $this->get('/checkout')->assertOk()->assertSee('data-buying-as', false);
    expect(Cart::query()->where('customer_id', $this->buyer->id)->firstOrFail()->customer_company_id)->toBe($this->company->id);
});

it('takes the group of the main manager (owner), the own one, or the pinned one (CO-06)', function (): void {
    $price = function (): int {
        actingCustomer($this->buyer);

        return app(ViewerContext::class)->group()->id;
    };
    $retail = $this->buyer->customer_group_id;

    expect($price())->toBe($retail);
    buyFor($this, $this->company->id);
    expect($price())->toBe($this->wholesale->id);

    companiesOn(['company_group_source' => CompanyGroupSource::Own]);
    expect($price())->toBe($retail);

    $pinned = CustomerGroup::factory()->create(['name' => 'Дилер']);
    $this->company->forceFill(['customer_group_id' => $pinned->id])->save();
    expect($price())->toBe($pinned->id);

    $this->company->forceFill(['customer_group_id' => null])->save();
    companiesOn(['company_group_source' => CompanyGroupSource::Owner]);
    $this->owner->forceFill(['is_blocked' => true])->save();
    expect($price())->toBe(CustomerGroup::retail()->id);
});

it('stores the company, its payer and the group on the order; «as myself» has none (CO-05, CA-26)', function (): void {
    buyFor($this, $this->company->id);
    $order = placeForCustomer($this->buyer, $this->product);

    expect($order->customer_company_id)->toBe($this->company->id)
        ->and($order->customer_id)->toBe($this->buyer->id)
        ->and($order->payer_snapshot['company']['inn'])->toBe('7707083893')
        ->and($order->customer_group_id)->toBe($this->wholesale->id)
        ->and($order->items->first()->price)->toBe('800.00');

    buyFor($this, null);
    $own = placeForCustomer($this->buyer, $this->product);

    expect($own->customer_company_id)->toBeNull()->and($own->payer_snapshot['company'])->toBeNull()->and($own->items->first()->price)->toBe('1000.00');
});

it('keeps the payer of a customer without members as before (CA-10, CX-10)', function (): void {
    $solo = makeCustomer();
    companyOf($solo, ['name' => 'ИП Один']);
    refreshCompany($solo->company);

    expect($solo->refresh()->in_companies)->toBeFalse();
    $order = placeForCustomer($solo, $this->product);

    expect($order->customer_company_id)->toBeNull()->and($order->payer_snapshot['company']['name'])->toBe('ИП Один');
});

it('refuses the order of a buyer above the limit, on the server (CO-08)', function (): void {
    $this->member->update(['order_limit' => '1500.00']);
    buyFor($this, $this->company->id);

    expect(fn () => placeForCustomer($this->buyer, $this->product, 2))->toThrow(SalesException::class, 'Сумма больше вашего предела');
    expect(Order::query()->count())->toBe(0);

    Cart::query()->delete();
    $order = placeForCustomer($this->buyer, $this->product, 1);
    expect($order->total)->toBe('800.00');

    // A manager has no limit.
    memberOf($this->company, $this->owner)->update(['order_limit' => '1.00']);
    $this->owner->forceFill(['active_company_id' => $this->company->id])->save();
    expect(placeForCustomer($this->owner->refresh(), $this->product)->customer_company_id)->toBe($this->company->id);
});

it('stops the checkout when the access changed since the page was shown (CO-04, CO-05)', function (): void {
    buyFor($this, $this->company->id);
    $cart = companyCart($this->buyer, $this->product);
    $data = checkoutData();
    $data = new $data(...array_merge(get_object_vars($data), ['shownCompany' => $this->company->id]));

    $this->member->delete();
    refreshCompany($this->company);
    actingCustomer($this->buyer);

    expect(fn () => app(OrderService::class)->createFromCart($cart, $data))->toThrow(CartChangedException::class);
    expect(Order::query()->count())->toBe(0);
});

it('applies the removal of the role to an open cart from the next request (CO-04)', function (): void {
    buyFor($this, $this->company->id);
    $cart = companyCart($this->buyer, $this->product);
    expect(app(CartService::class)->summary($cart)->itemsTotal)->toBe(80_000);

    $this->member->update(['role' => CompanyRole::Viewer]);
    actingCustomer($this->buyer);

    expect(app(CompanyAccess::class)->acting($this->buyer->refresh()))->toBeNull()
        ->and(app(CartService::class)->summary($cart)->itemsTotal)->toBe(100_000)
        ->and(app(CartService::class)->summary($cart)->hasChanges)->toBeTrue();
});

it('shows the chosen company on the checkout form and places the order for it (CO-05)', function (): void {
    buyFor($this, $this->company->id);
    $cart = companyCart($this->buyer, $this->product);

    $form = fillCheckout(livewireWithCart(CheckoutForm::class, $cart));
    $this->travel(30)->seconds();
    $form->call('submit')->assertHasNoErrors();

    expect(Order::query()->firstOrFail()->customer_company_id)->toBe($this->company->id);
});

it('prices by the list of the company and drops the personal one; off, the personal one (CP-02, CP-03)', function (): void {
    contractsOn();
    $personal = contractList([[$this->product, 1, '700.00']], $this->buyer);
    $companyList = contractList([[$this->product, 1, '555.55']]);
    $this->company->forceFill(['price_list_id' => $companyList->id])->save();
    refreshCompany($this->company);
    $contracts = app(ContractPrices::class);

    expect($contracts->priceListIdFor($this->buyer->refresh()))->toBe($personal->id);
    buyFor($this, $this->company->id);
    actingCustomer($this->buyer);
    expect($contracts->priceListIdFor($this->buyer->refresh()))->toBe($companyList->id);

    $order = placeForCustomer($this->buyer, $this->product);
    expect($order->items->first()->price)->toBe('555.55')->and($order->items->first()->price_list_id)->toBe($companyList->id);

    // Without a list of its own the company gives none (the personal one does not apply).
    $this->company->forceFill(['price_list_id' => null])->save();
    actingCustomer($this->buyer);
    expect($contracts->priceListIdFor($this->buyer->refresh()))->toBeNull();

    $this->company->forceFill(['price_list_id' => $companyList->id])->save();
    companiesOn(['companies_enabled' => false]);
    actingCustomer($this->buyer);
    expect($contracts->priceListIdFor($this->buyer->refresh()))->toBe($personal->id);
});

it('gives no points for company orders when the shop chose so (CO-05)', function (): void {
    buyFor($this, $this->company->id);
    actingCustomer($this->buyer);
    $access = app(CompanyAccess::class);

    expect($access->pointsBlocked($this->buyer->refresh()))->toBeFalse();
    companiesOn(['company_points' => CompanyPointsMode::None]);
    expect($access->pointsBlocked($this->buyer))->toBeTrue()
        ->and(app(LoyaltyPayments::class)->offer($this->buyer, app(ViewerContext::class)->group(), [100_000], 0))->toBeNull();
});

it('writes to the managers who asked about a buyer order, and names the company to staff (CO-11)', function (): void {
    Mail::fake();
    buyFor($this, $this->company->id);
    $silent = placeForCustomer($this->buyer, $this->product);
    Mail::assertNotSent(CompanyOrderMail::class);

    memberOf($this->company, $this->owner)->update(['notify_on_orders' => true]);
    $order = placeForCustomer($this->buyer, $this->product);

    Mail::assertSent(CompanyOrderMail::class, fn (CompanyOrderMail $mail): bool => $mail->hasTo($this->owner->email) && $mail->number === $order->number);

    expect((new NewRequestShopMail($order))->render())->toContain('Ромашка')
        ->and(app(StaffOrderNotifier::class)->content($order)['text'])->toContain('Компания: ООО «Ромашка»')
        ->and($silent->companyName())->toBe('ООО «Ромашка»');

    // The manager's own order for the company sends nothing to the manager.
    $this->owner->forceFill(['active_company_id' => $this->company->id])->save();
    placeForCustomer($this->owner->refresh(), $this->product);
    Mail::assertSentTimes(CompanyOrderMail::class, 1);
});

it('takes the group of the new main manager after a hand-over (CO-06, CO-10)', function (): void {
    buyFor($this, $this->company->id);
    $second = makeCustomer(['customer_group_id' => CustomerGroup::factory()->create(['name' => 'Партнёр'])->id]);
    addMember($this->company, $second, CompanyRole::Owner);
    $this->owner->delete();
    actingCustomer($this->buyer);

    expect($this->company->refresh()->customer_id)->toBe($second->id)
        ->and(app(ViewerContext::class)->group()->id)->toBe($second->customer_group_id);
});

it('shows the cabinet list of the company to managers and buyers only while buying for it (CP-09)', function (): void {
    contractsOn();
    $companyList = contractList([[$this->product, 1, '555.55']]);
    $this->company->forceFill(['price_list_id' => $companyList->id])->save();
    refreshCompany($this->company);
    buyFor($this, $this->company->id);

    $this->get(route('customer.contract-prices'))->assertOk()->assertSee('555,55');
    nextRequest();
    buyFor($this, null);
    $this->get(route('customer.contract-prices'))->assertNotFound();
});

it('refuses a reservation from the product page above the limit (CO-08)', function (): void {
    $this->member->update(['order_limit' => '500.00']);
    buyFor($this, $this->company->id);
    actingCustomer($this->buyer);
    $orders = app(OrderService::class);

    expect(fn () => $orders->createReservation($this->product, reservationData()))->toThrow(SalesException::class, 'Сумма больше вашего предела')
        ->and(Order::query()->count())->toBe(0);

    $this->member->update(['order_limit' => '800.00']);
    actingCustomer($this->buyer);
    expect($orders->createReservation($this->product, reservationData())->customer_company_id)->toBe($this->company->id);
});

it('compares the limit with the order and the reservation of one checkout together (CO-08, D-417)', function (): void {
    $reserved = sellable(['name' => 'Бронь', 'slug' => 'bron', 'base_price' => '1000.00', 'sales_mode' => SalesMode::Reservation]);
    $this->member->update(['order_limit' => '1500.00']);
    buyFor($this, $this->company->id);
    $cart = companyCart($this->buyer, $this->product);
    app(CartService::class)->add($cart, $reserved, 1);

    // Each part is 800 and within the limit, the sum is 1600.
    expect(fn () => app(OrderService::class)->createFromCart($cart, checkoutData()))->toThrow(SalesException::class, 'Сумма больше вашего предела')
        ->and(Order::query()->count())->toBe(0);

    $this->member->update(['order_limit' => '1600.00']);
    actingCustomer($this->buyer);
    app(OrderService::class)->createFromCart($cart, checkoutData());
    expect(Order::query()->pluck('total')->all())->toBe(['800.00', '800.00']);
});

it('compares the limit before points and the certificate (CO-08)', function (): void {
    pointsOn();
    certificatesOn();
    givePoints($this->buyer, 100);
    $certificate = issueCertificate(['amount' => 10000]);
    $this->member->update(['order_limit' => '750.00']);
    buyFor($this, $this->company->id);
    $cart = companyCart($this->buyer, $this->product);
    $cart->forceFill(['points_to_spend' => 100, 'gift_certificate_id' => $certificate->id])->save();

    // 800 minus 100 points and 100 of the certificate would be within the limit of 750.
    expect(fn () => app(OrderService::class)->createFromCart($cart, checkoutData()))->toThrow(SalesException::class, 'Сумма больше вашего предела')
        ->and(Order::query()->count())->toBe(0);

    $this->member->update(['order_limit' => '800.00']);
    actingCustomer($this->buyer);
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    expect($order->refresh()->points_discount)->toBe('100.00')->and($order->certificate_amount)->toBe('100.00')->and($order->total)->toBe('700.00');
});

it('stops a request whose «Покупаю как» changed between the read and the lock (CO-05, CO-08)', function (string $path): void {
    buyFor($this, $this->company->id);
    $inquiry = sellable(['name' => 'Запрос', 'slug' => 'zapros', 'sales_mode' => SalesMode::Inquiry]);
    $cart = companyCart($this->buyer, $this->product);
    expect(app(CompanyAccess::class)->acting($this->buyer->refresh())?->companyId)->toBe($this->company->id);

    // Removed by somebody else: the memberships this request has read still name the company.
    DB::table('company_members')->where('id', $this->member->id)->delete();
    $orders = app(OrderService::class);

    try {
        match ($path) {
            'checkout' => $orders->createFromCart($cart, checkoutData()),
            'reservation' => $orders->createReservation($this->product, reservationData()),
            'inquiry' => $orders->createInquiry($inquiry, inquiryData()),
        };
        $this->fail('The request was placed.');
    } catch (SalesException $e) {
        expect($e instanceof CartChangedException ? $e->reasons : [$e->getMessage()])->toBe([__('b2b.companies.checkout.changed')]);
    }

    expect(Order::query()->count())->toBe(0);
})->with(['checkout', 'reservation', 'inquiry']);
