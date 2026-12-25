<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A mailing cannot be changed or started; the message is shown to staff (Russian).
 */
final class MailingException extends RuntimeException {}
