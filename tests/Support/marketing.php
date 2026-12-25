<?php

declare(strict_types=1);

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingSkipReason;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Models\TelegramAccount;
use App\Services\Marketing\Contracts\MarketingComposer;
use App\Services\Marketing\MarketingComposers;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\MarketingDeferred;
use App\Settings\ReengagementSettings;

/**
 * Sets fields of the «Рассылки» settings; turns consent and one feature on by default.
 *
 * @param  array<string, mixed>  $values
 */
function marketingSettings(array $values = []): ReengagementSettings
{
    $settings = app(ReengagementSettings::class)->refresh();

    foreach ($values + ['consent_enabled' => true, 'mailings_enabled' => true] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/** A confirmed customer with consent on the channels (and a started Telegram chat for that channel). */
function consenting(bool $email = true, bool $telegram = false, array $attributes = []): Customer
{
    $customer = Customer::factory()->create($attributes);
    $customer->forceFill([
        'marketing_email_at' => $email ? now() : null,
        'marketing_telegram_at' => $telegram ? now() : null,
    ])->save();

    if ($telegram) {
        TelegramAccount::factory()->chatStarted()->create()->forceFill(['customer_id' => $customer->id])->save();
    }

    return $customer->fresh();
}

/** @param  array<string, mixed>  $extra */
function queuedMessage(Customer $customer, MarketingChannel $channel = MarketingChannel::Email, array $extra = []): MarketingMessage
{
    static $number = 0;

    return MarketingMessage::query()->create($extra + [
        'kind' => MarketingMessageKind::Mailing,
        'channel' => $channel,
        'customer_id' => $customer->id,
        'dedupe_key' => 'test:'.(++$number).':'.$customer->id,
        'priority' => 5,
    ]);
}

/** A composer of every kind; counts the abandoned messages and returns `$result` when set. */
final class FakeComposer implements MarketingComposer
{
    public int $composed = 0;

    /** @var list<int> */
    public array $abandoned = [];

    public MarketingContent|MarketingSkipReason|MarketingDeferred|null $result = null;

    public function supports(MarketingMessageKind $kind): bool
    {
        return true;
    }

    public function compose(MarketingMessage $message, Customer $customer): MarketingContent|MarketingSkipReason|MarketingDeferred
    {
        $this->composed++;

        return $this->result ?? new MarketingContent(
            subject: "Скидки\r\nBcc: x@example.test",
            body: 'Привет! <script>alert(1)</script>',
            telegramHtml: 'Привет!',
            telegramButtonText: 'Открыть',
            telegramUrl: 'https://shop.example.test/tg?to=go_x',
        );
    }

    public function abandon(MarketingMessage $message): void
    {
        $this->abandoned[] = $message->id;
    }
}

function fakeComposer(): FakeComposer
{
    $composer = new FakeComposer;
    app(MarketingComposers::class)->register($composer);

    return $composer;
}
