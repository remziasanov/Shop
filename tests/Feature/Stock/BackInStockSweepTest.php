<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';

use App\Enums\CategoryAccessMode;
use App\Enums\OrderStatus;
use App\Enums\SalesMode;
use App\Filament\Resources\StockSubscriptions\Pages\ListStockSubscriptions;
use App\Jobs\SendBackInStockNotification;
use App\Mail\BackInStockMail;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Orders\OrderService;
use App\Services\Stock\BackInStockService;
use App\Services\Stock\StockService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * BS-06, BS-07: the sweep of `shop:notify-back-in-stock` and what the message says.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    Mail::fake();
});

describe('one message after the stock grows by any path (BS-06)', function (): void {
    $once = function (Product $product): void {
        expect(bisSweep())->toBe(1)->and(bisSweep())->toBe(0);
        Mail::assertQueued(BackInStockMail::class, 1);
        expect(StockSubscription::query()->sole()->notified_at)->not->toBeNull();
    };

    it('after setStock (import or admin edit)', function () use ($once): void {
        $product = sellable(['stock_qty' => 0]);
        bisRequest($product);
        expect(bisSweep())->toBe(0);
        Mail::assertNothingOutgoing();

        bisRestock($product);
        $once($product);
    });

    it('after the cancel of an order returns the stock', function () use ($once): void {
        $product = sellable(['stock_qty' => 1, 'sales_mode' => SalesMode::Cart]);
        $order = app(OrderService::class)->createFromCart(cartWith($product), checkoutData());
        bisRequest($product);
        expect($product->fresh()->availableQty())->toBe(0)->and(bisSweep())->toBe(0);

        app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled);
        $once($product);
    });

    it('after a reservation expires', function () use ($once): void {
        $product = sellable(['stock_qty' => 1]);
        $order = app(OrderService::class)->createReservation($product, reservationData());
        bisRequest($product);
        expect(bisSweep())->toBe(0);

        $this->travelTo($order->reserved_until->addMinute());
        $this->artisan('shop:expire-reservations')->assertSuccessful();
        $once($product);
    });

    it('through the scheduled command', function (): void {
        $product = sellable(['stock_qty' => 0]);
        bisRequest($product);
        bisRestock($product);

        $this->artisan('shop:notify-back-in-stock')->expectsOutputToContain('1')->assertSuccessful();
        $this->artisan('shop:notify-back-in-stock')->assertSuccessful();
        Mail::assertQueued(BackInStockMail::class, 1);
    });
});

it('claims a request before queueing, so a parallel run queues no second job (BS-06)', function (): void {
    Queue::fake();
    $product = sellable(['stock_qty' => 3]);
    $request = bisRequest($product);

    expect(bisSweep())->toBe(1)->and(bisSweep())->toBe(0);
    Queue::assertPushed(SendBackInStockNotification::class, 1);
    expect($request->refresh()->notified_at)->not->toBeNull();

    // The conditional update itself: a request claimed by another run between the query and the claim is skipped.
    $request->update(['notified_at' => null]);
    DB::listen(function ($query) use ($request): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'inner join') && str_contains($query->sql, 'stock_subscriptions')) {
            DB::table('stock_subscriptions')->where('id', $request->id)->update(['notified_at' => now()]);
        }
    });

    expect(bisSweep())->toBe(0);
    Queue::assertPushed(SendBackInStockNotification::class, 1);
});

it('sends oldest first up to the run limit (BS-11)', function (): void {
    bisSettings(['stock_subscription_run_limit' => 10]);
    $product = sellable(['stock_qty' => 3]);

    foreach (range(1, 13) as $i) {
        bisRequest($product, ['email' => "buyer{$i}@example.com"]);
    }

    expect(bisSweep())->toBe(10)
        ->and(StockSubscription::query()->whereNull('notified_at')->orderBy('id')->pluck('email')->all())->toBe(['buyer11@example.com', 'buyer12@example.com', 'buyer13@example.com'])
        ->and(bisSweep())->toBe(3);
});

it('stops at the deadline and goes on with the next run (NF-70)', function (): void {
    bisRequest(sellable(['stock_qty' => 3]));

    expect(app(BackInStockService::class)->sweep(microtime(true) - 1))->toBe(0)
        ->and(BackInStockService::SWEEP_SECONDS)->toBeLessThanOrEqual(40)
        ->and(bisSweep())->toBe(1);
});

it('waits for the threshold of available stock', function (): void {
    bisSettings(['stock_subscription_threshold' => 3]);
    $product = sellable(['stock_qty' => 4, 'reserved_qty' => 2]);
    bisRequest($product);

    expect(bisSweep())->toBe(0);
    bisRestock($product, 5);
    expect(bisSweep())->toBe(1);
});

it('does not fail when more is reserved than in stock', function (): void {
    $product = sellable(['stock_qty' => 0, 'reserved_qty' => 4]);
    bisRequest($product);

    expect(bisSweep())->toBe(0);
});

it('counts a unit that is not tracked any more, or «под заказ», as available', function (string $case): void {
    $product = sellable(['stock_qty' => 0, 'sales_mode' => SalesMode::Cart]);
    bisRequest($product);

    match ($case) {
        'unit not tracked' => app(StockService::class)->setStock($product, null),
        'shop tracking off' => sales(['stock_tracking' => false]),
        'backorder on' => sales(['allow_backorder' => true]),
    };

    expect(bisSweep())->toBe(1);
})->with(['unit not tracked', 'shop tracking off', 'backorder on']);

it('watches the variant, not the card', function (): void {
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard([], $size);
    $small = variantOf($card, [$size->values[0]], ['stock_qty' => 0]);
    $medium = variantOf($card, [$size->values[1]], ['stock_qty' => 0]);
    bisRequest($card, variant: $small);

    bisRestock($medium);
    expect(bisSweep())->toBe(0);

    bisRestock($small);
    expect(bisSweep())->toBe(1);
    Mail::assertQueued(BackInStockMail::class, function (BackInStockMail $mail) use ($card, $small): bool {
        return $mail->productName === $card->name && $mail->variantLabel !== null && str_contains($mail->variantLabel, 'S')
            && str_contains($mail->url, '/product/'.$card->slug.'?variant='.$small->id);
    });
});

it('waits while the product or variant cannot be offered, or the feature is off', function (string $case): void {
    $size = optionWith('Размер', ['S']);
    $card = variantCard([], $size);
    $variant = variantOf($card, [$size->values[0]], ['stock_qty' => 5]);
    bisRequest($card, variant: $variant);

    match ($case) {
        'inactive product' => $card->update(['is_active' => false]),
        'deleted product' => $card->delete(),
        'inactive variant' => $variant->update(['is_active' => false]),
        'deleted variant' => $variant->delete(),
        'showcase mode' => $card->update(['sales_mode' => SalesMode::Showcase]),
        'price on request' => $card->update(['price_on_request' => true]),
        'switched off' => bisSettings(['stock_subscriptions_enabled' => false]),
    };

    expect(bisSweep())->toBe(0);
    Mail::assertNothingOutgoing();
})->with(['inactive product', 'deleted product', 'inactive variant', 'deleted variant', 'showcase mode', 'price on request', 'switched off']);

it('skips expired requests', function (): void {
    bisRequest(sellable(), ['expires_at' => now()->subMinute()]);

    expect(bisSweep())->toBe(0);
});

it('returns the request to waiting when the product ran out before the job ran (BS-07)', function (): void {
    Queue::fake();
    $product = sellable(['stock_qty' => 1]);
    $request = bisRequest($product);
    bisSweep();
    app(StockService::class)->setStock($product->fresh(), 0);

    (new SendBackInStockNotification($request->id))->handle(app(BackInStockService::class));

    Mail::assertNothingOutgoing();
    expect($request->refresh()->notified_at)->toBeNull();

    bisRestock($product);
    expect(bisSweep())->toBe(1);
});

it('sends nothing for a cancelled request whose job was queued', function (): void {
    Queue::fake();
    $request = bisRequest(sellable());
    bisSweep();
    $request->delete();

    (new SendBackInStockNotification($request->id))->handle(app(BackInStockService::class));

    Mail::assertNothingOutgoing();
});

it('shows and prices each recipient by their own group and leaks nothing to the next (risk 3, BS-07)', function (): void {
    $hidden = Category::factory()->create();
    $open = Category::factory()->create();
    $wholesale = CustomerGroup::factory()->create(['code' => 'opt2', 'name' => 'Опт']);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);
    $secret = sellable(['category_id' => $hidden->id, 'name' => 'Оптовый набор', 'base_price' => '1000.00']);
    $shared = sellable(['category_id' => $open->id, 'name' => 'Общий товар', 'base_price' => '1000.00']);
    gpTier($secret, $wholesale, 1, '700.00');
    gpTier($shared, $wholesale, 1, '800.00');
    $customer = Customer::factory()->create(['customer_group_id' => $wholesale->id, 'email' => 'opt@example.com']);

    // The wholesale one first (its group must not stick to the guest that follows) and last (the viewer must be reset).
    bisRequest($shared, ['customer_id' => $customer->id, 'email' => $customer->email]);
    bisRequest($secret, ['email' => 'guest@example.com']);
    bisRequest($shared, ['email' => 'guest@example.com']);
    bisRequest($secret, ['customer_id' => $customer->id, 'email' => $customer->email]);

    expect(bisSweep())->toBe(3);

    $mails = Mail::queued(BackInStockMail::class)->map(fn (BackInStockMail $mail): string => $mail->to[0]['address'].'|'.$mail->productName.'|'.str_replace(["\u{202F}", "\u{00A0}"], ' ', (string) $mail->price))->sort()->values()->all();

    expect($mails)->toBe(['guest@example.com|Общий товар|1 000 ₽', 'opt@example.com|Общий товар|800 ₽', 'opt@example.com|Оптовый набор|700 ₽'])
        ->and(StockSubscription::query()->whereNull('notified_at')->sole()->email)->toBe('guest@example.com');

    // The viewer of the process is the guest again.
    expect(app(ViewerContext::class)->group()->isGuest())->toBeTrue();
});

it('writes the letter in Russian with one product and nothing else (BS-07)', function (): void {
    $mail = new BackInStockMail('Кресло *Уют*', 'Размер: M', 'https://shop.example.com/product/kreslo?variant=7', '1 000 ₽');
    $html = $mail->render();

    expect($mail->envelope()->subject)->toBe('Снова в наличии: Кресло *Уют*')
        ->and($mail->timeout)->toBe(30)
        ->and($html)->toContain('Кресло *Уют*')->toContain('Размер: M')->toContain('1 000 ₽')->toContain('Количество ограничено')
        ->toContain('Вы просили сообщить о поступлении этого товара. Других писем по этой просьбе не будет.')
        ->toContain('https://shop.example.com/product/kreslo?variant=7')
        ->not->toContain('<em>Уют</em>');
});

it('drops the recipient group also when the sweep or the job fails inside it (BS-07)', function (): void {
    $group = CustomerGroup::factory()->create(['code' => 'opt3', 'name' => 'Опт']);
    $customer = Customer::factory()->create(['customer_group_id' => $group->id]);
    $product = sellable();
    $request = bisRequest($product, ['customer_id' => $customer->id, 'email' => $customer->email]);
    Event::listen('eloquent.retrieved: '.Product::class, fn () => throw new RuntimeException('boom'));

    expect(bisSweep())->toBe(0)
        ->and(app(ViewerContext::class)->group()->isGuest())->toBeTrue();

    $request->update(['notified_at' => now()]);

    expect(fn () => app(BackInStockService::class)->deliver($request->id))->toThrow(RuntimeException::class)
        ->and(app(ViewerContext::class)->group()->isGuest())->toBeTrue();
});

it('treats a blocked account as «Гость», in the sweep and in the message (BS-06)', function (): void {
    $hidden = Category::factory()->create();
    $wholesale = CustomerGroup::factory()->create(['code' => 'opt4', 'name' => 'Опт']);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);
    $secret = sellable(['category_id' => $hidden->id, 'base_price' => '1000.00']);
    $shared = sellable(['base_price' => '1000.00']);
    gpTier($secret, $wholesale, 1, '700.00');
    gpTier($shared, $wholesale, 1, '800.00');
    $customer = Customer::factory()->create(['customer_group_id' => $wholesale->id, 'is_blocked' => true]);
    $waiting = bisRequest($secret, ['customer_id' => $customer->id, 'email' => $customer->email]);
    bisRequest($shared, ['customer_id' => $customer->id, 'email' => $customer->email]);

    expect(bisSweep())->toBe(1)
        ->and($waiting->refresh()->notified_at)->toBeNull();
    Mail::assertQueued(BackInStockMail::class, 1);
    Mail::assertQueued(BackInStockMail::class, fn (BackInStockMail $mail): bool => str_replace(["\u{202F}", "\u{00A0}"], ' ', (string) $mail->price) === '1 000 ₽');
});

it('loads the groups of a chunk at once, not one per request (NF-70)', function (): void {
    $group = CustomerGroup::factory()->create(['code' => 'opt5', 'name' => 'Опт']);
    $product = sellable(['sales_mode' => SalesMode::Showcase]);
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(BackInStockService::class)->sweep();
        $count = count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'customer_groups')));
        DB::disableQueryLog();

        return $count;
    };
    $add = function () use ($group, $product): void {
        $customer = Customer::factory()->create(['customer_group_id' => $group->id]);
        bisRequest($product, ['customer_id' => $customer->id, 'email' => $customer->email]);
    };

    $add();
    $queries();
    $one = $queries();
    collect(range(1, 5))->each($add);

    expect($queries())->toBe($one);
});

it('sends again for a new request that got the id of a deleted one (MySQL 5.7)', function (): void {
    $account = TelegramAccount::factory()->chatStarted()->create();
    connectTelegramBot();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $attributes = ['channel' => 'telegram', 'email' => null, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id];
    $product = sellable();
    $first = bisRequest($product, $attributes);
    bisSweep();
    $id = $first->id;
    $first->delete();

    $this->travel(1)->hours();
    $second = bisRequest($product, $attributes);
    StockSubscription::query()->whereKey($second->id)->update(['id' => $id]);
    bisSweep();

    expect(TelegramMessage::query()->count())->toBe(2)
        ->and(Http::recorded()->count())->toBe(2);
});

it('logs and keeps no full address when the letter cannot be sent, and shows «Не доставлено» (NF-15, BS-10)', function (): void {
    Mail::swap(new MailManager(app()));
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('550 <secret.person@example.com> mailbox unavailable');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });
    config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing'], 'queue.default' => 'database', 'app.debug' => false]);
    $log = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$log): void {
        $log[] = $event->message.' '.implode(' ', array_map(fn (mixed $value): string => $value instanceof Throwable ? (string) $value : (string) json_encode($value), $event->context));
    });
    $request = bisRequest(sellable(), ['email' => 'secret.person@example.com']);

    bisSweep();

    foreach (range(1, 4) as $attempt) {
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
        $this->travel(10)->minutes();
    }

    $failed = DB::table('failed_jobs')->pluck('exception');

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($failed)->toHaveCount(1)
        ->and($failed->first())->toContain('s***@example.com')
        ->and(implode("\n", $log))->toContain('s***@example.com')->not->toContain('secret.person')
        ->and($failed->first())->not->toContain('secret.person')
        ->and($request->refresh()->failed_at)->not->toBeNull();

    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ListStockSubscriptions::class)
        ->assertTableColumnStateSet('state', 'Не доставлено', $request)
        ->filterTable('state', 'notified')
        ->assertCanNotSeeTableRecords([$request])
        ->filterTable('state', 'failed')
        ->assertCanSeeTableRecords([$request]);
});

it('marks a request whose job failed for good as not delivered, never a waiting one (BS-10)', function (): void {
    Log::spy();
    $sent = bisRequest(sellable(), ['notified_at' => now()]);
    $waiting = bisRequest(sellable());

    (new SendBackInStockNotification($sent->id))->failed(new RuntimeException('secret@example.com'));
    (new SendBackInStockNotification($waiting->id))->failed(new RuntimeException('secret@example.com'));

    expect($sent->refresh()->failed_at)->not->toBeNull()->and($waiting->refresh()->failed_at)->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), '@'))->twice();
});
