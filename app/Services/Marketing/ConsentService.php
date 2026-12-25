<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use App\Models\Customer;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Services\Customers\EmailNormalizer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of the consent state (SB-03, SB-05, D-291): `customers.marketing_*_at` and the journal change
 * together, in one transaction. Consent comes from the buyer only; there is no way for staff to give it.
 */
final class ConsentService
{
    private const USER_AGENT_LENGTH = 255;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly ConsentTexts $texts,
    ) {}

    /**
     * Gives consent on the channels (both by default). Nothing happens while the consent switch is off, for an
     * anonymized account, or for a channel that already has consent.
     *
     * @param  list<MarketingChannel>|null  $channels
     * @return int channels that changed
     */
    public function grant(Customer $customer, MarketingConsentSource $source, ?array $channels = null, ?string $ip = null, ?string $userAgent = null): int
    {
        if (! $source->mayGrant()) {
            throw new InvalidArgumentException('Only the buyer can give consent.');
        }

        if (! $this->features->consent()) {
            return 0;
        }

        return $this->write($customer, $source, $channels ?? MarketingChannel::cases(), $ip, $userAgent);
    }

    /**
     * @param  list<MarketingChannel>  $channels
     */
    private function write(Customer $customer, MarketingConsentSource $source, array $channels, ?string $ip, ?string $userAgent): int
    {
        $textId = $this->texts->currentId();

        return DB::transaction(function () use ($customer, $source, $channels, $textId, $ip, $userAgent): int {
            $locked = $this->lock($customer);

            if ($locked === null || $locked->anonymized_at !== null) {
                return 0;
            }

            $now = now();
            $rows = [];

            foreach ($channels as $channel) {
                $column = self::column($channel);

                if ($locked->{$column} !== null) {
                    continue;
                }

                $locked->forceFill([$column => $now]);
                $rows[] = $this->row($locked, $channel, MarketingConsentAction::Granted, $source, $textId, $ip, $userAgent);
            }

            $this->save($locked, $customer, $rows);

            return count($rows);
        });
    }

    /**
     * The consent of the demonstration customers (NF-125): `shop:demo` switches nothing on, so the switch is not asked;
     * only addresses of the reserved demonstration domain.
     */
    public function grantDemo(Customer $customer): int
    {
        if (! str_ends_with((string) $customer->email, '@example.test')) {
            throw new InvalidArgumentException('Only demonstration customers.');
        }

        return $this->write($customer, MarketingConsentSource::Registration, MarketingChannel::cases(), null, null);
    }

    /**
     * The checkbox of the checkout: only for a signed-in customer without consent on any channel (SB-04).
     */
    public function grantAtCheckout(Customer $customer, ?string $ip, ?string $userAgent): int
    {
        return $this->mayAskAtCheckout($customer)
            ? $this->grant($customer, MarketingConsentSource::Checkout, null, $ip, $userAgent)
            : 0;
    }

    public function mayAskAtCheckout(?Customer $customer): bool
    {
        return $customer !== null && $this->features->consent()
            && $customer->marketing_email_at === null && $customer->marketing_telegram_at === null;
    }

    /**
     * Withdraws consent on a channel. Works whatever the switches say (SB-07). Repeating it writes nothing.
     *
     * @return bool true when the state changed
     */
    public function revoke(Customer $customer, MarketingChannel $channel, MarketingConsentSource $source, ?string $ip = null, ?string $userAgent = null, ?User $staff = null, ?int $messageId = null, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($customer, $channel, $source, $ip, $userAgent, $staff, $messageId, $reason): bool {
            $locked = $this->lock($customer);
            $column = self::column($channel);

            if ($locked === null || $locked->{$column} === null) {
                return false;
            }

            $locked->forceFill([$column => null]);
            $row = $this->row($locked, $channel, MarketingConsentAction::Revoked, $source, null, $ip, $userAgent);
            $row['user_id'] = $staff?->id;
            $row['marketing_message_id'] = $messageId;
            $row['reason'] = $reason !== null && $reason !== '' ? mb_substr($reason, 0, 200) : null;

            $this->save($locked, $customer, [$row]);

            return true;
        });
    }

    /**
     * SB-13: the confirmed new address keeps the e-mail consent; the journal records the change under the version the
     * consent was given with. The delivery failure marks belong to the old address and go (SB-12).
     */
    public function recordEmailChange(Customer $customer, ?string $ip = null, ?string $userAgent = null): void
    {
        // Nothing to record and nothing to clear: no query (NF-115).
        if ($customer->marketing_email_at === null && $customer->marketing_email_failed_at === null && (int) $customer->marketing_email_failures === 0) {
            return;
        }

        DB::transaction(function () use ($customer, $ip, $userAgent): void {
            $locked = $this->lock($customer);

            if ($locked === null) {
                return;
            }

            $locked->forceFill(['marketing_email_failed_at' => null, 'marketing_email_failures' => 0]);
            $rows = [];

            if ($locked->marketing_email_at !== null) {
                $textId = MarketingConsent::query()->where('customer_id', $locked->id)
                    ->where('channel', MarketingChannel::Email->value)->whereNotNull('consent_text_id')
                    ->orderByDesc('id')->value('consent_text_id');
                $rows[] = $this->row($locked, MarketingChannel::Email, MarketingConsentAction::Granted, MarketingConsentSource::EmailChanged, $textId !== null ? (int) $textId : null, $ip, $userAgent);
            }

            $this->save($locked, $customer, $rows);
        });
    }

    /**
     * SB-05: an HMAC of the canonical address, so a complaint can be answered after anonymization.
     */
    public static function emailKey(string $email): string
    {
        return hash_hmac('sha256', EmailNormalizer::normalizeOrLower($email), (string) config('app.key'));
    }

    public static function column(MarketingChannel $channel): string
    {
        return match ($channel) {
            MarketingChannel::Email => 'marketing_email_at',
            MarketingChannel::Telegram => 'marketing_telegram_at',
        };
    }

    private function lock(Customer $customer): ?Customer
    {
        return Customer::query()->whereKey($customer->getKey())->lockForUpdate()->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Customer $customer, MarketingChannel $channel, MarketingConsentAction $action, MarketingConsentSource $source, ?int $textId, ?string $ip, ?string $userAgent): array
    {
        return [
            'customer_id' => $customer->id,
            'email_key' => self::emailKey($customer->email),
            'channel' => $channel->value,
            'action' => $action->value,
            'source' => $source->value,
            'consent_text_id' => $textId,
            'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, self::USER_AGENT_LENGTH) : null,
            'user_id' => null,
            'marketing_message_id' => null,
            'reason' => null,
            'created_at' => now(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function save(Customer $locked, Customer $passed, array $rows): void
    {
        $locked->save();

        if ($rows !== []) {
            MarketingConsent::query()->insert($rows);
        }

        // The caller keeps working with its own instance.
        foreach (['marketing_email_at', 'marketing_telegram_at', 'marketing_email_failed_at', 'marketing_email_failures'] as $column) {
            $passed->setAttribute($column, $locked->getAttribute($column));
            $passed->syncOriginalAttribute($column);
        }
    }
}
