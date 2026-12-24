<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A saved view cannot be written (RP-21): the message is shown to the staff member.
 */
final class TableViewException extends RuntimeException {}
