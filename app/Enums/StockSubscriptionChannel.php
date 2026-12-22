<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where the «back in stock» message goes (BS-03).
 */
enum StockSubscriptionChannel: string
{
    case Email = 'email';
    case Telegram = 'telegram';

    public function label(): string
    {
        return __('back_in_stock.channels.'.$this->value);
    }
}
