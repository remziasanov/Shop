<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * QO-03: a file the quick order does not take; the message is shown to the customer.
 */
class QuickOrderFileException extends RuntimeException {}
