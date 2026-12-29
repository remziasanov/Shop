<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * IX-06: one import at a time, an automatic one is running (or a decided one cannot start yet).
 */
final class ImportBusyException extends RuntimeException {}
