<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kinds of advertising messages (SB-02, ML-01). Only App\\Services\\Marketing creates them.
 */
enum MarketingMessageKind: string
{
    case AbandonedCart = 'abandoned_cart';
    case ChainWelcome = 'chain_welcome';
    case ChainWinback = 'chain_winback';
    case ChainRepeat = 'chain_repeat';
    case Mailing = 'mailing';

    /** ML-05: the order in which kinds win when several are due at once; lower goes first. */
    public function planOrder(): int
    {
        return match ($this) {
            self::ChainWelcome => 1,
            self::AbandonedCart => 2,
            self::ChainRepeat => 3,
            self::ChainWinback => 4,
            self::Mailing => 5,
        };
    }

    /** ML-01: the outbox priority, smaller is sent first. */
    public function priority(): int
    {
        return $this === self::Mailing ? 5 : 1;
    }

    /** ML-04: how long a queued row stays worth sending; null = set by the mailing (ML-15). */
    public function ttlHours(): ?int
    {
        return match ($this) {
            self::AbandonedCart => 48,
            self::ChainWelcome, self::ChainWinback, self::ChainRepeat => 168,
            self::Mailing => null,
        };
    }

    public function chain(): ?TriggerChain
    {
        return match ($this) {
            self::ChainWelcome => TriggerChain::Welcome,
            self::ChainWinback => TriggerChain::Winback,
            self::ChainRepeat => TriggerChain::Repeat,
            default => null,
        };
    }

    public function label(): string
    {
        return __('reengagement.kinds.'.$this->value);
    }
}
