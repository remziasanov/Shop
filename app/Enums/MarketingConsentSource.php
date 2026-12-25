<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a consent row comes from (SB-05).
 */
enum MarketingConsentSource: string
{
    case Registration = 'registration';
    case Checkout = 'checkout';
    case Account = 'account';
    case MiniApp = 'miniapp';
    case UnsubscribeLink = 'unsubscribe_link';
    case ListUnsubscribe = 'list_unsubscribe';
    case TelegramButton = 'telegram_button';
    case TelegramStop = 'telegram_stop';
    case Admin = 'admin';
    case EmailChanged = 'email_changed';
    case DeliveryFailed = 'delivery_failed';

    /** SB-10, D-291: only the buyer can give consent; these are the actions of the buyer. */
    public function mayGrant(): bool
    {
        return in_array($this, [self::Registration, self::Checkout, self::Account, self::MiniApp], true);
    }

    public function label(): string
    {
        return __('consent.sources.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
