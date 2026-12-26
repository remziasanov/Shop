<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Exports\ExportResource;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Widgets\CertificateGuessWidget;
use App\Models\Customer;
use App\Models\Export;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Settings\LoyaltySettings;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * NF-148, NF-151 (part 1a): with everything off the storefront makes no certificate query. The HTML of the pages is
 * covered by CheckoutOffStateTest and BundleOffStateTest.
 */
it('makes no certificate or points query on the storefront and in a checkout while off', function (): void {
    sales(['min_order_amount' => 0]);
    $cart = cartWith(sellable(['name' => 'Товар']));
    $queries = fn (): array => collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => preg_match('/gift_certificate(?!_id)|loyalty_/', $query['query']) === 1 || in_array('loyalty', $query['bindings'], true))
        ->values()->all();
    DB::enableQueryLog();

    $this->withCookie('cart', $cart->token)->get('/cart')->assertOk();
    app(OrderService::class)->createFromCart(cartWith(sellable(['name' => 'Второй'])), checkoutData());

    expect($queries())->toBe([]);

    // Part 1b: the checkout page reads the switch. The settings group is cached (as in production), so it is read once.
    app(LoyaltySettings::class)->certificates_enabled;
    app()->forgetScopedInstances();
    DB::flushQueryLog();

    $this->withCookie('cart', $cart->token)->get('/checkout')->assertOk();

    expect($queries())->toBe([]);
});

it('shows nothing of certificates on the dashboard, the customer card and the exports list while off (NF-148)', function (): void {
    $admin = User::factory()->admin()->create();
    $customer = Customer::factory()->create();
    Export::factory()->create(['user_id' => $admin->id]);
    $this->actingAs($admin);
    // The settings group is read once and then comes from the settings cache, as on the hosting.
    app(LoyaltySettings::class)->certificates_enabled;
    DB::enableQueryLog();

    foreach ([Dashboard::getUrl(), CustomerResource::getUrl('view', ['record' => $customer]), ExportResource::getUrl('index')] as $url) {
        // The menu entry of the settings page is the one thing NF-148 allows.
        $html = str_replace(__('shop.settings.loyalty.title'), '', (string) $this->get($url)->assertOk()->getContent());
        expect($html)->not->toContain('certificate')->not->toContain('Сертификат')->not->toContain('сертификат');
    }

    Livewire::test(Dashboard::class)->assertDontSee('сертификат');
    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->assertDontSee('Сертификат');
    Livewire::test(ListExports::class)->assertDontSee('Сертификат');

    $queries = collect(DB::getQueryLog());

    expect($queries->filter(fn (array $query): bool => preg_match('/gift_certificate(?!_id)|loyalty_/', $query['query']) === 1)->values()->all())->toBe([])
        ->and($queries->filter(fn (array $query): bool => str_contains($query['query'], 'settings') && in_array('loyalty', $query['bindings'], true))->values()->all())->toBe([])
        ->and(CertificateGuessWidget::canView())->toBeFalse();
});
