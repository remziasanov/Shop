<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use RuntimeException;

/**
 * An error that is not a mail error but quoted an email address (NF-15, D-226). The message starts with the class of
 * the original. Built by `MailDeliveryException::sanitize()`.
 */
final class ScrubbedException extends RuntimeException {}
