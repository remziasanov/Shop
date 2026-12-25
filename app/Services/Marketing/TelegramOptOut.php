<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentSource;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;

/**
 * SB-09: refusing advertising from Telegram (the button under a message, or `/stop`). `/start` never gives consent back.
 */
final class TelegramOptOut
{
    public function __construct(private readonly ConsentService $consent) {}

    public function optOut(TelegramAccount $account, MarketingConsentSource $source, ?int $telegramMessageId = null): void
    {
        $customer = $account->customer_id !== null ? Customer::query()->find($account->customer_id) : null;

        if ($customer === null) {
            return;
        }

        $this->consent->revoke($customer, MarketingChannel::Telegram, $source, messageId: $this->outboxId($account, $telegramMessageId));
    }

    private function outboxId(TelegramAccount $account, ?int $telegramMessageId): ?int
    {
        if ($telegramMessageId === null) {
            return null;
        }

        $key = TelegramMessage::query()->where('telegram_account_id', $account->id)->where('message_id', $telegramMessageId)->value('dedupe_key');

        return is_string($key) ? MarketingMessage::query()->where('dedupe_key', $key)->value('id') : null;
    }
}
