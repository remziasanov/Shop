<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

use App\Enums\SalesMode;
use App\Enums\StockSubscriptionChannel;
use App\Livewire\Storefront\StockSubscriptionForm;
use App\Models\Customer;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use App\Services\Access\ViewerContext;
use App\Services\Content\DefaultPageTemplates;
use App\Settings\TelegramSettings;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * BS-01, BS-02, BS-03, BS-05: where the button is, the form, the channels and the limits.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    Mail::fake();
});

describe('where the button is (BS-01)', function (): void {
    it('replaces «Нет в наличии» only in the cart, reservation and both modes', function (SalesMode $mode, bool $shown): void {
        $product = sellable(['stock_qty' => 0, 'sales_mode' => $mode]);

        $response = $this->get(route('product.show', $product->slug))->assertOk();
        $response->{$shown ? 'assertSee' : 'assertDontSee'}('data-action="notify"', false);
    })->with([
        'cart' => [SalesMode::Cart, true],
        'reservation' => [SalesMode::Reservation, true],
        'both' => [SalesMode::Both, true],
        'inquiry' => [SalesMode::Inquiry, false],
        'showcase' => [SalesMode::Showcase, false],
    ]);

    it('is not shown in stock, with «под заказ», without tracking, with price on request or when switched off', function (string $case): void {
        $product = sellable(['stock_qty' => 0, 'sales_mode' => SalesMode::Cart]);

        match ($case) {
            'in stock' => $product->forceFill(['stock_qty' => 3])->save(),
            'backorder' => sales(['allow_backorder' => true]),
            'shop does not track stock' => sales(['stock_tracking' => false]),
            'unit not tracked' => $product->forceFill(['stock_qty' => null])->save(),
            'price on request' => $product->update(['price_on_request' => true]),
            'switched off' => bisSettings(['stock_subscriptions_enabled' => false]),
        };

        $this->get(route('product.show', $product->slug))->assertOk()->assertDontSee('data-action="notify"', false);
    })->with(['in stock', 'backorder', 'shop does not track stock', 'unit not tracked', 'price on request', 'switched off']);

    it('marks each variant in the variant JSON and renders the button for the picker', function (): void {
        $size = optionWith('Размер', ['S', 'M']);
        $card = variantCard([], $size);
        variantOf($card, [$size->values[0]], ['stock_qty' => 0]);
        variantOf($card, [$size->values[1]], ['stock_qty' => 4]);

        $html = $this->get(route('product.show', $card->slug))->assertOk()->getContent();
        preg_match('#<script type="application/json" id="variant-data">(.*?)</script>#s', $html, $json);
        $variants = json_decode($json[1], true)['variants'];

        expect(array_map(fn (array $v): bool => ($v['n'] ?? 0) === 1, $variants))->toBe([true, false])
            ->and($html)->toContain('data-stock-subscription')->toContain('current.can.notify');
    });

    it('renders no form for a card whose variants are all in stock', function (): void {
        $size = optionWith('Размер', ['S']);
        $card = variantCard([], $size);
        variantOf($card, [$size->values[0]], ['stock_qty' => 4]);

        $this->get(route('product.show', $card->slug))->assertOk()->assertDontSee('data-stock-subscription', false);
    });

    it('opens the form with ?notify=1', function (): void {
        $product = sellable(['stock_qty' => 0]);

        $this->get(route('product.show', ['slug' => $product->slug, 'notify' => 1]))->assertSee('x-data="{ open: true }" data-stock-subscription', false);
        $this->get(route('product.show', $product->slug))->assertSee('x-data="{ open: false }" data-stock-subscription', false);
    });

    it('links from the cards of listings and from favorites to the product page with ?notify=1', function (): void {
        $product = sellable(['stock_qty' => 0]);
        $link = route('product.show', $product->slug).'?notify=1';

        $this->get(route('catalog.category', $product->category->slug))->assertSee($link, false)->assertSee('data-action="notify"', false);

        $customer = Customer::factory()->create();
        $customer->wishlistItems()->create(['product_id' => $product->id]);
        signInCustomer($this, $customer);
        $this->get(route('favorites'))->assertOk()->assertSee($link, false);
    });
});

describe('the form (BS-02, BS-05)', function (): void {
    it('keeps the guest address with the consent time and IP and sends nothing', function (): void {
        $product = sellable(['stock_qty' => 0]);

        bisGuestSubmit($this, $product, ' Ivan@Example.COM ')->assertHasNoErrors()->assertSet('sent', true)->assertSee('Сообщим, когда товар появится');

        $row = StockSubscription::query()->sole();
        expect($row->email)->toBe('ivan@example.com')
            ->and($row->channel)->toBe(StockSubscriptionChannel::Email)
            ->and($row->recipient_key)->toBe(StockSubscription::emailKey('ivan@example.com'))
            ->and($row->consent_at)->not->toBeNull()
            ->and($row->consent_ip)->toBe('127.0.0.1')
            ->and($row->expires_at->diffInDays(now(), true))->toBeGreaterThan(179.9);
        Mail::assertNothingOutgoing();
    });

    it('requires the address and the consent checkbox from a guest', function (): void {
        $product = sellable(['stock_qty' => 0]);

        bisForm($this, $product)->call('submit')->assertHasErrors(['email', 'consent']);
        bisForm($this, $product)->set('email', 'not-an-address')->set('consent', true)->call('submit')->assertHasErrors('email');

        expect(StockSubscription::query()->count())->toBe(0);
    });

    it('answers the same for a new and a waiting address and keeps one row', function (): void {
        $product = sellable(['stock_qty' => 0]);

        $first = bisGuestSubmit($this, $product);
        $second = bisGuestSubmit($this, $product);

        $visible = fn ($form): string => (string) preg_replace('/wire:(snapshot|effects|id)="[^"]*"/', '', $form->html());
        expect($second->get('sent'))->toBeTrue()
            ->and($visible($second))->toBe($visible($first))
            ->and(StockSubscription::query()->count())->toBe(1);
    });

    it('replaces a closed or expired request with a new one', function (): void {
        $product = sellable(['stock_qty' => 0]);
        $old = bisRequest($product, ['email' => 'ivan@example.com', 'notified_at' => now()->subDay()]);

        bisGuestSubmit($this, $product)->assertSet('sent', true);

        $row = StockSubscription::query()->sole();
        expect($row->id)->not->toBe($old->id)->and($row->notified_at)->toBeNull();
    });

    it('asks a card with variants for a variant', function (): void {
        $size = optionWith('Размер', ['S']);
        $card = variantCard([], $size);
        $variant = variantOf($card, [$size->values[0]], ['stock_qty' => 0]);

        bisGuestSubmit($this, $card)->assertHasErrors('form');
        bisGuestSubmit($this, $card, params: ['variantId' => $variant->id])->assertSet('sent', true);

        expect(StockSubscription::query()->sole()->only(['variant_id', 'variant_key']))->toBe(['variant_id' => $variant->id, 'variant_key' => $variant->id]);
    });

    it('refuses a unit that can be bought', function (): void {
        $product = sellable(['stock_qty' => 3]);
        $form = bisForm($this, $product)->set('email', 'a@example.com')->set('consent', true)->call('submit');

        $form->assertHasErrors('form');
        expect(StockSubscription::query()->count())->toBe(0);
    });

    it('stops bots and too fast submits with FormGuard', function (): void {
        $product = sellable(['stock_qty' => 0]);

        bisForm($this, $product)->set('email', 'a@example.com')->set('consent', true)->set('website', 'spam')->call('submit')->assertHasErrors('form');
        Livewire\Livewire::test(StockSubscriptionForm::class, ['productId' => $product->id])
            ->set('email', 'a@example.com')->set('consent', true)->call('submit')->assertHasErrors('form');

        expect(StockSubscription::query()->count())->toBe(0);
    });

    it('takes at most 10 new requests an hour from one network', function (): void {
        foreach (range(1, 10) as $i) {
            RateLimiter::clear('sales-form:127.0.0.1');
            bisGuestSubmit($this, sellable(['stock_qty' => 0]), "buyer{$i}@example.com")->assertHasNoErrors();
        }

        RateLimiter::clear('sales-form:127.0.0.1');
        bisGuestSubmit($this, sellable(['stock_qty' => 0]), 'last@example.com')->assertHasErrors('form')->assertSee(__('sales.guard.generic'));

        expect(StockSubscription::query()->count())->toBe(10);
        AtomicRateLimiter::hit('stock-subscribe:'.ClientIpKey::of('127.0.0.1'), 3600);
    });

    it('keeps at most 20 waiting requests per recipient, refused alike for a waiting product', function (): void {
        $product = sellable(['stock_qty' => 0]);
        bisRequest($product, ['email' => 'ivan@example.com']);

        foreach (range(1, 19) as $i) {
            bisRequest(sellable(['stock_qty' => 0]), ['email' => 'ivan@example.com']);
        }

        bisGuestSubmit($this, $product)->assertHasErrors('form')->assertSee(__('sales.guard.generic'));
        RateLimiter::clear('sales-form:127.0.0.1');
        bisGuestSubmit($this, sellable(['stock_qty' => 0]))->assertHasErrors('form');

        expect(StockSubscription::query()->count())->toBe(20);
    });

    it('takes the account address of a signed-in customer without a checkbox and shows «Вы подписаны»', function (): void {
        $product = sellable(['stock_qty' => 0]);
        $customer = Customer::factory()->create(['email' => 'client@example.com']);
        signInCustomer($this, $customer);

        $page = $this->get(route('product.show', $product->slug))->assertSee('client@example.com')->assertDontSee('id="bs-consent"', false)->assertDontSee('id="bs-email"', false);
        expect(bisPageSubmit($this, $product)['sent'])->toBeTrue();

        $row = StockSubscription::query()->sole();
        expect($row->customer_id)->toBe($customer->id)->and($row->email)->toBe('client@example.com')->and($row->consent_ip)->toBe('127.0.0.1');
        nextRequest();
        app(ViewerContext::class)->beginRequest();
        expect(html_entity_decode((string) $this->get(route('product.show', $product->slug))->getContent()))->toContain('"subscribed":[[0]');
    });
});

describe('Telegram (BS-03)', function (): void {
    beforeEach(fn () => connectTelegramBot());

    it('subscribes a Mini App visitor with one tap, without an address', function (): void {
        $account = TelegramAccount::factory()->chatStarted()->create();
        $product = sellable(['stock_qty' => 0]);
        bisMiniApp($this, $account);

        bisForm($this, $product)->assertSee('data-notify-telegram', false)->assertDontSee('type="email"', false)->call('submit')->assertSet('sent', true);

        $row = StockSubscription::query()->sole();
        expect($row->channel)->toBe(StockSubscriptionChannel::Telegram)
            ->and($row->telegram_account_id)->toBe($account->id)
            ->and($row->recipient_key)->toBe('t:'.$account->id)
            ->and($row->email)->toBeNull()
            ->and($row->consent_at)->not->toBeNull();
    });

    it('asks for an address when the bot cannot write to the visitor or the event is off', function (string $case): void {
        $account = $case === 'blocked' ? TelegramAccount::factory()->chatStarted()->blocked()->create()
            : TelegramAccount::factory()->create($case === 'not started' ? [] : ['chat_started_at' => now()]);

        if ($case === 'event off') {
            app(TelegramSettings::class)->fill(['notify_back_in_stock' => false])->save();
        }

        bisMiniApp($this, $account);
        bisForm($this, sellable(['stock_qty' => 0]))->assertSee('type="email"', false)->assertDontSee('data-notify-telegram', false);
    })->with(['not started', 'blocked', 'event off']);

    it('lets a customer with a linked Telegram choose the channel', function (): void {
        $customer = Customer::factory()->create();
        $account = TelegramAccount::factory()->chatStarted()->create();
        $account->forceFill(['customer_id' => $customer->id])->save();
        signInCustomer($this, $customer);
        $product = sellable(['stock_qty' => 0]);
        $other = sellable(['stock_qty' => 0]);

        $this->get(route('product.show', $product->slug))->assertSee('data-notify-channel', false);
        bisPageSubmit($this, $product);
        bisPageSubmit($this, $other, ['channel' => 'telegram']);

        expect(StockSubscription::query()->orderBy('id')->pluck('channel')->all())->toBe([StockSubscriptionChannel::Email, StockSubscriptionChannel::Telegram]);
    });
});

it('has the purpose and the term in the policy and consent templates of new installs (NF-69)', function (): void {
    $pages = collect(DefaultPageTemplates::all())->keyBy('slug');

    foreach ([DefaultPageTemplates::PRIVACY_SLUG, DefaultPageTemplates::CONSENT_SLUG] as $slug) {
        expect($pages[$slug]['content'])->toContain('уведомлени')->toContain('поступлени')->toContain('180 дней');
    }
});

it('keeps the product page within the query budget with the form (NF-67)', function (): void {
    $product = sellable(['stock_qty' => 0]);
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard([], $size);
    variantOf($card, [$size->values[0]], ['stock_qty' => 0]);
    variantOf($card, [$size->values[1]], ['stock_qty' => 4]);
    $customer = Customer::factory()->create();

    foreach ([null, $customer] as $viewer) {
        if ($viewer !== null) {
            signInCustomer($this, $viewer);
        }

        foreach ([$product, $card] as $item) {
            nextRequest();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('product.show', $item->slug))->assertOk()->assertSee('data-stock-subscription', false);
            expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(30);
        }
    }
});
