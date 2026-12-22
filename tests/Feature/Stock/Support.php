<?php

declare(strict_types=1);

use App\Livewire\Storefront\StockSubscriptionForm;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use App\Services\Access\ViewerContext;
use App\Services\Stock\BackInStockService;
use App\Services\Stock\StockService;
use App\Settings\CatalogSettings;
use App\Support\TelegramMode;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * @param  array<string, mixed>  $values
 */
function bisSettings(array $values): CatalogSettings
{
    $settings = app(CatalogSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/** A waiting request of a unit that is out of stock. */
function bisRequest(Product $product, array $attributes = [], ?ProductVariant $variant = null): StockSubscription
{
    return StockSubscription::factory()->create($attributes + ['product_id' => $product->id, 'variant_id' => $variant?->id]);
}

function bisRestock(Product|ProductVariant $unit, int $qty = 5): void
{
    app(StockService::class)->setStock($unit->fresh(), $qty);
}

function bisSweep(): int
{
    return app(BackInStockService::class)->sweep();
}

/** The Mini App session of the account (TM-03), for the next requests and Livewire calls. */
function bisMiniApp(TestCase $test, TelegramAccount $account): void
{
    $data = [TelegramMode::SESSION_KEY => true, TelegramMode::ACCOUNT_KEY => $account->id, TelegramMode::USER_KEY => $account->telegram_user_id];
    $test->withSession($data);
    session($data);
}

/**
 * The form of a product, past the minimum fill time of FormGuard.
 *
 * @param  array<string, mixed>  $params
 */
function bisForm(TestCase $test, Product $product, array $params = []): Testable
{
    // The singleton of the viewer lives as long as the test: a new request starts fresh.
    app(ViewerContext::class)->beginRequest();
    request()->setLaravelSession(app('session.store'));
    $form = Livewire::test(StockSubscriptionForm::class, $params + ['productId' => $product->id]);
    $test->travel(5)->seconds();

    return $form;
}

/** A guest sends the form with the address and consent. */
function bisGuestSubmit(TestCase $test, Product $product, string $email = 'ivan@example.com', array $params = []): Testable
{
    return bisForm($test, $product, $params)->set('email', $email)->set('consent', true)->call('submit');
}

/**
 * A real Livewire round trip from the product page (the session and the sign-in of the request, unlike Livewire::test):
 * the form's snapshot of the page is sent to the update endpoint with a submit.
 *
 * @param  array<string, mixed>  $updates
 * @return array<string, mixed> the public state after the submit
 */
function bisPageSubmit(TestCase $test, Product $product, array $updates = []): array
{
    nextRequest();
    app(ViewerContext::class)->beginRequest();
    $html = (string) $test->get(route('product.show', $product->slug))->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $matches);
    $snapshot = collect($matches[1])
        ->map(fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES))
        ->first(fn (string $raw): bool => (json_decode($raw, true)['memo']['name'] ?? '') === 'storefront.stock-subscription-form');
    expect($snapshot)->not->toBeNull();

    $test->travel(5)->seconds();
    nextRequest();
    app(ViewerContext::class)->beginRequest();
    $response = $test->postJson(app('livewire')->getUpdateUri(), ['components' => [[
        'snapshot' => $snapshot,
        'updates' => (object) $updates,
        'calls' => [['path' => '', 'method' => 'submit', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();

    return json_decode((string) $response->json('components.0.snapshot'), true)['data'];
}
