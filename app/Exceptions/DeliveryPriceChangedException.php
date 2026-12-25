<?php

declare(strict_types=1);

namespace App\Exceptions;

/** DZ-08: the price differs from the one the page showed; nothing was created, the customer confirms the new price. */
final class DeliveryPriceChangedException extends SalesException {}
