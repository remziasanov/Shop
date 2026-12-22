<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A link between products that cannot be saved (RL-02); the message is shown to the manager.
 */
final class ProductRelationException extends RuntimeException {}
