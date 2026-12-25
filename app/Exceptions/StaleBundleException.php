<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** BN-34: the composition changed between the pre-read and the lock; the attempt is repeated once. */
final class StaleBundleException extends RuntimeException {}
