<?php

declare(strict_types=1);

namespace App\Exceptions;

use LogicException;

/** DL-02: the driver does not have this capability. */
class CarrierUnsupported extends LogicException {}
