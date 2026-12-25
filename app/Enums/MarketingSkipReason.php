<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a marketing message is not sent (SB-11, ML-06).
 */
enum MarketingSkipReason: string
{
    case ConsentDisabled = 'consent_disabled';
    case NoConsent = 'no_consent';
    case EmailUnverified = 'email_unverified';
    case Blocked = 'blocked';
    case DeletionRequested = 'deletion_requested';
    case Anonymized = 'anonymized';
    case EmailUndeliverable = 'email_undeliverable';
    case NoTelegram = 'no_telegram';
    case ChatNotStarted = 'chat_not_started';
    case BotBlocked = 'bot_blocked';
    case TelegramStopped = 'telegram_stopped';
    case FeatureDisabled = 'feature_disabled';
    case Expired = 'expired';
    case NoContent = 'no_content';
    case CartChanged = 'cart_changed';
    case Ordered = 'ordered';
    case NothingAvailable = 'nothing_available';
    case BelowMinimum = 'below_minimum';
    case NotInSegment = 'not_in_segment';
    case ConditionNotMet = 'condition_not_met';
    case PromoUnavailable = 'promo_unavailable';
    case RecipientRejected = 'recipient_rejected';

    public function label(): string
    {
        return __('reengagement.skip_reasons.'.$this->value);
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
