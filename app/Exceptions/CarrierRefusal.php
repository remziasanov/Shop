<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** DL-03: the service answered that it cannot do this (direction, weight, wrong data). Not a failure; never shown to a buyer. */
class CarrierRefusal extends RuntimeException {}
