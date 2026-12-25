<?php

declare(strict_types=1);

namespace App\Enums;

/** How a delivery calculation may reach the services (DL-09, DL-10, DL-11). */
enum QuoteMode: string
{
    /** A buyer is waiting: 2 s / 4 s, the breaker and the limits apply. */
    case Storefront = 'storefront';
    /** A staff action: 3 s / 10 s, the breaker does not block. */
    case Staff = 'staff';
    /** No request at all: form submit and saves inside a transaction use what is stored. */
    case Stored = 'stored';
}
