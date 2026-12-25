<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/** A rule of the delivery zones was violated; the message is a Russian text safe to show to a staff member. */
final class DeliveryZoneException extends DomainException {}
