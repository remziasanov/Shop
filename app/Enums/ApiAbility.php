<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * API-04: what an API token may do.
 */
enum ApiAbility: string
{
    case OrdersRead = 'orders.read';
    case OrdersContacts = 'orders.contacts';
    case StockRead = 'stock.read';
    case StockWrite = 'stock.write';
    case PricesRead = 'prices.read';
    case PricesWrite = 'prices.write';
}
