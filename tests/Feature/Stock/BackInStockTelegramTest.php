<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';

use App\Enums\TelegramMessageKind;
use App\Enums\TelegramMessageStatus;
use App\Jobs\SendBackInStockNotification;
use App\Jobs\SendCustomerTelegramMessage;
use App\Mail\BackInStockMail;
use App\Models\Customer;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Services\Stock\BackInStockService;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Services\Telegram\MiniApp\TelegramStartParamResolver;
use App\Services\Telegram\TelegramBotSetup;
use App\Services\Telegram\TelegramClient;
use App\Settings\TelegramSettings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * BS-03, BS-07: the message in Telegram and the letter that replaces it.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    config(['app.url' => 'https://shop.example.com']);
    connectTelegramBot(['miniapp_enabled' => true]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
    Mail::fake();
});

function bisSent(): array
{
    return Http::recorded(fn ($request): bool => str_contains((string) $request->url(), '/sendMessage'))->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}

/** @return array{0: TelegramAccount, 1: Customer} */
function bisLinked(array $account = []): array
{
    $customer = Customer::factory()->create(['email' => 'client@example.com']);
    $telegram = TelegramAccount::factory()->chatStarted()->create($account);
    $telegram->forceFill(['customer_id' => $customer->id])->save();

    return [$telegram, $customer];
}

it('sends a Mini App guest one message with «Открыть товар», once', function (): void {
    $account = TelegramAccount::factory()->chatStarted()->create();
    $product = sellable(['stock_qty' => 0, 'name' => 'Кресло <Уют>']);
    $request = bisRequest($product, ['channel' => 'telegram', 'email' => null, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);
    bisRestock($product);

    expect(bisSweep())->toBe(1);
    // A repeated run and a repeated job add nothing (dedupe `bis:{id}`).
    bisSweep();
    app(BackInStockService::class)->deliver($request->id);

    $sent = bisSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['chat_id'])->toBe((string) $account->telegram_user_id)
        ->and($sent[0]['text'])->toContain('Кресло &lt;Уют&gt;')->toContain('Товар снова в наличии')->toContain('Количество ограничено')->toContain('Других писем')
        ->and($sent[0]['reply_markup']['inline_keyboard'][0][0])->toBe(['text' => 'Открыть товар', 'web_app' => ['url' => app(TelegramBotSetup::class)->miniAppUrl().'?to=p_'.$product->id]])
        ->and($sent[0]['reply_markup']['inline_keyboard'][1][0]['callback_data'])->toBe('tn:stop');

    $row = TelegramMessage::query()->sole();
    expect($row->dedupe_key)->toBe('bis:'.$request->id.':'.$request->created_at->getTimestamp())
        ->and($row->order_id)->toBeNull()
        ->and($row->kind)->toBe(TelegramMessageKind::BackInStock)
        ->and($row->status)->toBe(TelegramMessageStatus::Sent);
    Mail::assertNothingOutgoing();
});

it('sends a customer the message and no letter', function (): void {
    [$account, $customer] = bisLinked();
    $product = sellable(['stock_qty' => 2]);
    bisRequest($product, ['channel' => 'telegram', 'email' => null, 'customer_id' => $customer->id, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);

    bisSweep();

    expect(bisSent())->toHaveCount(1);
    Mail::assertNothingOutgoing();
});

it('replaces an unavailable Telegram with a letter to a customer and closes a guest request with «skipped»', function (string $case, string $reason): void {
    [$account, $customer] = bisLinked();
    $guest = TelegramAccount::factory()->chatStarted()->create();
    $product = sellable(['stock_qty' => 2]);
    $own = bisRequest($product, ['channel' => 'telegram', 'email' => null, 'customer_id' => $customer->id, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);
    $anonymous = bisRequest($product, ['channel' => 'telegram', 'email' => null, 'telegram_account_id' => $guest->id, 'recipient_key' => 't:'.$guest->id]);
    match ($case) {
        'bot blocked' => TelegramAccount::query()->update(['bot_blocked_at' => now()]),
        'notifications stopped' => TelegramAccount::query()->update(['notify_enabled' => false]),
        'event off in the shop' => app(TelegramSettings::class)->fill(['notify_back_in_stock' => false])->save(),
    };

    bisSweep();

    expect(bisSent())->toBe([]);
    Mail::assertQueued(BackInStockMail::class, 1);
    Mail::assertQueued(BackInStockMail::class, fn (BackInStockMail $mail): bool => $mail->hasTo('client@example.com'));
    expect($own->refresh()->notified_at)->not->toBeNull()
        ->and($anonymous->refresh()->notified_at)->not->toBeNull()
        ->and(TelegramMessage::query()->where('dedupe_key', $anonymous->messageKey())->sole()->only(['status', 'error']))->toBe(['status' => TelegramMessageStatus::Skipped, 'error' => $reason]);
})->with([
    'bot blocked' => ['bot blocked', 'bot_blocked'],
    'notifications stopped' => ['notifications stopped', 'notifications_stopped'],
    'event off in the shop' => ['event off in the shop', 'feature_disabled'],
]);

it('writes the letter when the customer switched the event off', function (): void {
    [$account, $customer] = bisLinked();
    $customer->forceFill(['telegram_notify_events' => ['back_in_stock']])->save();
    bisRequest(sellable(), ['channel' => 'telegram', 'email' => null, 'customer_id' => $customer->id, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);

    bisSweep();

    expect(bisSent())->toBe([]);
    Mail::assertQueued(BackInStockMail::class, 1);
});

it('writes the letter when Telegram refuses at send time', function (): void {
    app()->forgetInstance(Factory::class);
    Http::clearResolvedInstances();
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
    [$account, $customer] = bisLinked();
    $request = bisRequest(sellable(), ['channel' => 'telegram', 'email' => null, 'customer_id' => $customer->id, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);

    bisSweep();
    app(BackInStockService::class)->deliver($request->id);

    expect(TelegramMessage::query()->sole()->status)->toBe(TelegramMessageStatus::Failed);
    Mail::assertQueued(BackInStockMail::class, 1);
});

it('does not send a queued message of a cancelled request', function (): void {
    $account = TelegramAccount::factory()->chatStarted()->create();
    $request = bisRequest(sellable(), ['channel' => 'telegram', 'email' => null, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);
    Queue::fake();
    bisSweep();
    (new SendBackInStockNotification($request->id))->handle(app(BackInStockService::class));
    $request->delete();

    $row = TelegramMessage::query()->sole();
    expect(app(CustomerTelegramNotifier::class)->deliveryBlock($row))->toBe('recipient_changed');
});

it('opens the variant from the `to` parameter of the button (TM-08)', function (): void {
    $size = optionWith('Размер', ['S']);
    $card = variantCard([], $size);
    $variant = variantOf($card, [$size->values[0]]);

    $response = app(TelegramStartParamResolver::class)->resolve('p_'.$card->id.'_'.$variant->id, request());

    expect($response->getTargetUrl())->toBe(route('product.show', ['slug' => $card->slug, 'variant' => $variant->id]));
});

it('writes the letter from the delivery job, as with the database queue (BS-03)', function (string $case): void {
    app()->forgetInstance(Factory::class);
    Http::clearResolvedInstances();
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
    Queue::fake([SendCustomerTelegramMessage::class]);
    [$account, $customer] = bisLinked();
    $guest = TelegramAccount::factory()->chatStarted()->create();
    $product = sellable();
    $own = bisRequest($product, ['channel' => 'telegram', 'email' => null, 'customer_id' => $customer->id, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);
    $anonymous = bisRequest($product, ['channel' => 'telegram', 'email' => null, 'telegram_account_id' => $guest->id, 'recipient_key' => 't:'.$guest->id]);

    bisSweep();
    Mail::assertNothingOutgoing();

    if ($case === 'notifications stopped meanwhile') {
        TelegramAccount::query()->update(['notify_enabled' => false]);
    }

    Queue::pushed(SendCustomerTelegramMessage::class)->each(
        fn (SendCustomerTelegramMessage $job) => $job->handle(app(TelegramClient::class), app(CustomerTelegramNotifier::class)),
    );

    Mail::assertQueued(BackInStockMail::class, 1);
    Mail::assertQueued(BackInStockMail::class, fn (BackInStockMail $mail): bool => $mail->hasTo('client@example.com'));
    expect($own->refresh()->failed_at)->toBeNull()
        ->and($anonymous->refresh()->failed_at)->not->toBeNull();
})->with(['refused by Telegram', 'notifications stopped meanwhile']);

it('queues nothing for an account that belongs to another customer by now (BS-03, NF-62)', function (): void {
    Queue::fake([SendCustomerTelegramMessage::class]);
    [$account, $customer] = bisLinked();
    $request = bisRequest(sellable(), ['channel' => 'telegram', 'email' => null, 'customer_id' => $customer->id, 'telegram_account_id' => $account->id, 'recipient_key' => 't:'.$account->id]);
    $account->forceFill(['customer_id' => Customer::factory()->create()->id])->save();

    bisSweep();

    Queue::assertNothingPushed();
    expect(TelegramMessage::query()->sole()->only(['dedupe_key', 'status', 'error']))
        ->toBe(['dedupe_key' => $request->messageKey(), 'status' => TelegramMessageStatus::Skipped, 'error' => 'recipient_changed']);
    Mail::assertQueued(BackInStockMail::class, fn (BackInStockMail $mail): bool => $mail->hasTo('client@example.com'));
});
