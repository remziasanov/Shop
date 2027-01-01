<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The part of the shop a function of the «Что можно включить» page belongs to (HN-05). The order of the cases is the
 * order on the page.
 */
enum FeatureArea: string
{
    case Sales = 'sales';
    case Delivery = 'delivery';
    case Catalog = 'catalog';
    case Warehouse = 'warehouse';
    case Prices = 'prices';
    case Marketing = 'marketing';
    case Content = 'content';
    case Integrations = 'integrations';
    case Telegram = 'telegram';
    case Security = 'security';

    public function label(): string
    {
        return __('help_features.areas.'.$this->value);
    }
}
