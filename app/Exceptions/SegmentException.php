<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A segment cannot be saved or deleted; the message is Russian and safe to show.
 */
class SegmentException extends RuntimeException {}
