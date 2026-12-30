<?php

declare(strict_types=1);

use App\Enums\CarrierCheckResult;
use App\Enums\HintKind;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\DeliveryCity;
use App\Models\DeliveryCounter;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\User;
use App\Services\Delivery\Carriers\CarrierBreaker;
use App\Services\Delivery\Hints\AddressHints;
use App\Services\Delivery\Hints\DadataClient;
use App\Settings\DeliverySettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/*
 * AH-01…AH-08 with recorded answers: the service cannot be reached from here, so the shape of its answers is assumed from
 * its documentation and has to be checked (NF-137).
 */

const HINT_KEY = 'test-hint-key-9876';

beforeEach(function (): void {
    $this->withoutVite();
    Http::preventStrayRequests();
});

function dadataAnswer(): array
{
    return ['suggestions' => [['value' => 'г <b>Казань</b>', 'data' => ['region_kladr_id' => '1600000000000', 'city' => 'Казань', 'postal_code' => '420000', 'geo_lat' => '55.79', 'geo_lon' => '49.1', 'fias_id' => 'secret-extra']]]];
}

function hintsOn(array $settings = []): void
{
    deliverySettings($settings + [
        'policy_updated' => true, 'hints_key' => HINT_KEY, 'hints_check' => ['result' => CarrierCheckResult::Ok->value, 'at' => now()->toIso8601String()], 'address_hints_enabled' => true,
    ]);
}

it('has no route and no script while off, and none for a session without an address page (AH-01)', function (): void {
    $this->postJson('/address/suggest', ['kind' => 'city', 'q' => 'Каз'])->assertNotFound();
    $product = sellable();
    $this->get('/checkout')->assertDontSee('addressHints', false);

    hintsOn();
    $this->postJson('/address/suggest', ['kind' => 'city', 'q' => 'Каз'])->assertNotFound();
    Http::assertNothingSent();
});

it('proxies only the allowed fields and keeps the key and the visitor out (AH-02, AH-07)', function (): void {
    hintsOn();
    Http::fake([DadataClient::URL => Http::response(dadataAnswer())]);
    Log::spy();
    $session = $this->withSession(['address_hints' => true]);

    $response = $session->postJson('/address/suggest', ['kind' => 'city', 'q' => 'Каз'])->assertOk();
    $rows = $response->json('suggestions');
    expect(array_keys($rows[0]))->toBe(['text', 'region', 'city', 'line', 'postal', 'lat', 'lon'])
        ->and($rows[0]['region'])->toBe('16')->and($rows[0]['text'])->not->toContain('<')
        ->and($response->getContent())->not->toContain(HINT_KEY)->not->toContain('secret-extra');

    Http::assertSent(fn ($request): bool => $request->url() === DadataClient::URL && $request->hasHeader('Authorization', 'Token '.HINT_KEY)
        && array_keys($request->data()) === ['query', 'count', 'from_bound', 'to_bound']);
    Log::shouldNotHaveReceived('warning');

    // The cache answers without the service and without the counter (AH-04).
    $session->postJson('/address/suggest', ['kind' => 'city', 'q' => 'каз'])->assertOk();
    Http::assertSentCount(1);
    expect((int) DeliveryCounter::query()->value('value'))->toBe(1)->and(DeliveryRequest::query()->where('carrier', 'dadata')->count())->toBe(1);
});

it('refuses short, long, unknown and extra parameters (AH-02)', function (array $body): void {
    hintsOn();
    $this->withSession(['address_hints' => true])->postJson('/address/suggest', $body)->assertUnprocessable();
    Http::assertNothingSent();
})->with([
    'short' => [['kind' => 'city', 'q' => 'Ка']],
    'long' => [['kind' => 'city', 'q' => str_repeat('а', 101)]],
    'kind' => [['kind' => 'house', 'q' => 'Каз']],
    'region' => [['kind' => 'city', 'q' => 'Каз', 'region' => 'zz']],
    'extra' => [['kind' => 'city', 'q' => 'Каз', 'url' => 'https://example.com']],
]);

it('limits a visitor to thirty requests a minute (AH-03)', function (): void {
    hintsOn();
    Http::fake([DadataClient::URL => Http::response(dadataAnswer())]);

    foreach (range(1, 30) as $i) {
        $this->withSession(['address_hints' => true])->postJson('/address/suggest', ['kind' => 'city', 'q' => 'Каз'])->assertOk();
    }

    $this->withSession(['address_hints' => true])->postJson('/address/suggest', ['kind' => 'city', 'q' => 'Каз'])->assertStatus(429);
});

it('stops at the daily limit and starts again the next day (AH-03)', function (): void {
    hintsOn(['hints_daily_limit' => 100]);
    Http::fake([DadataClient::URL => Http::response(dadataAnswer())]);
    DeliveryCounter::query()->insert(['day' => now()->toDateString(), 'name' => 'hints', 'value' => 99]);
    $hints = app(AddressHints::class);

    expect($hints->suggest(HintKind::City, 'Казань'))->toHaveCount(1)->and($hints->suggest(HintKind::City, 'Самара'))->toBe([]);
    Http::assertSentCount(1);

    $this->travel(1)->days();
    expect($hints->suggest(HintKind::City, 'Самара'))->toHaveCount(1);
});

it('stays quiet through failures and pauses after three (AH-05)', function (): void {
    hintsOn();
    Http::fake([DadataClient::URL => Http::response('', 500)]);
    $hints = app(AddressHints::class);

    foreach (['Аааа', 'Бббб', 'Вввв', 'Гггг'] as $query) {
        expect($hints->suggest(HintKind::City, $query))->toBe([]);
    }

    Http::assertSentCount(3);
});

it('asks nobody for a city the shop already knows five times over (AH-04)', function (): void {
    hintsOn();

    foreach (range(1, 5) as $i) {
        DeliveryCity::query()->create(['region_code' => '16', 'name' => 'Казань-'.$i, 'city_key' => 'казань '.$i, 'points_count' => $i]);
    }

    expect(app(AddressHints::class)->suggest(HintKind::City, 'Казань'))->toHaveCount(5);
    Http::assertNothingSent();
});

it('adds a named city to the list only after the service named it (AH-06)', function (): void {
    hintsOn();
    Http::fake([DadataClient::URL => Http::response(dadataAnswer())]);
    $hints = app(AddressHints::class);
    $hints->rememberCity('16', 'Выдуманск');
    expect(DeliveryCity::query()->count())->toBe(0);

    $hints->suggest(HintKind::City, 'Каз');
    $hints->rememberCity('16', 'Казань');
    expect(DeliveryCity::query()->sole()->city_key)->toBe('казань');
});

it('is switched on only with a checked key and the policy, and never shows the key (AH-01, NF-131)', function (): void {
    Cache::flush();
    $this->actingAs(User::factory()->admin()->create());
    Http::fake([DadataClient::URL => Http::response(dadataAnswer())]);

    Livewire::test(ManageDeliverySettings::class)->fillForm(['address_hints_enabled' => true])->call('save');
    expect(app(DeliverySettings::class)->refresh()->address_hints_enabled)->toBeFalse();

    Livewire::test(ManageDeliverySettings::class)->set('data.hints_key_input', HINT_KEY)->call('checkHints')
        ->assertDontSee(HINT_KEY)
        ->fillForm(['policy_updated' => true, 'address_hints_enabled' => true])->call('save')->assertHasNoFormErrors()
        ->assertDontSee(HINT_KEY);

    $settings = app(DeliverySettings::class)->refresh();
    expect($settings->address_hints_enabled)->toBeTrue()->and($settings->hints_key)->toBe(HINT_KEY);
});

it('shows the fields in the address book only where asked, never the key (AH-06)', function (bool $shown): void {
    hintsOn(['hints_in_account' => $shown]);
    signInCustomer($this, makeCustomer());
    $response = $this->get(route('customer.addresses'))->assertOk()->assertDontSee(HINT_KEY);

    if ($shown) {
        $response->assertSee('addressHints', false)->assertSessionHas('address_hints', true);
    } else {
        $response->assertDontSee('addressHints', false)->assertSessionMissing('address_hints');
    }
})->with([true, false]);

it('shows them at the checkout, with the plain form too (AH-06)', function (): void {
    hintsOn();
    Livewire::withCookie('cart', cartWith(sellable())->token)->test(CheckoutForm::class)->assertSee('addressHints', false)->assertDontSee(HINT_KEY);
});

it('limits a session to three hundred requests an hour (AH-03)', function (): void {
    hintsOn();
    Http::fake([DadataClient::URL => Http::response(dadataAnswer())]);
    $ask = fn () => $this->withSession(['address_hints' => true])->postJson('/address/suggest', ['kind' => 'city', 'q' => 'Каз']);

    for ($minute = 0; $minute < 10; $minute++) {
        for ($i = 0; $i < 30; $i++) {
            $ask()->assertOk();
        }
        $this->travel(61)->seconds();
    }

    $ask()->assertStatus(429);
});

it('does not stand in the way of the checkout when the service times out (AH-05, AH-08)', function (): void {
    hintsOn();
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
    expect(app(AddressHints::class)->suggest(HintKind::City, 'Казань'))->toBe([]);

    resetFormGuard();
    $component = livewireWithCart(CheckoutForm::class, cartWith(sellable()));
    fillCheckout($component);
    Carbon::setTestNow(now()->addSeconds(5));
    $component->call('submit')->assertHasNoErrors();
    expect(Order::query()->count())->toBe(1);
});

it('counts the failures of the hints under a lock (AH-03)', function (): void {
    config()->set('shop.hint_lock_wait', 0);
    $breaker = app(CarrierBreaker::class);
    $held = cache()->lock('delivery:breaker:hints:lock', 10);
    expect($held->get())->toBeTrue();

    // While another request holds the counter, nothing is read and written past it.
    $breaker->hintsFailed();
    expect(cache()->get('delivery:breaker:hints:count'))->toBeNull();
    $held->release();

    foreach (range(1, CarrierBreaker::HINT_THRESHOLD - 1) as $i) {
        $breaker->hintsFailed();
    }

    expect($breaker->hintsPaused())->toBeFalse();
    $breaker->hintsFailed();
    expect($breaker->hintsPaused())->toBeTrue();
});
