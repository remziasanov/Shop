<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * An import the acting staff member may not start, with a message for them (CP-11: a colleague's price list columns).
 */
final class ImportRefusedException extends RuntimeException {}
