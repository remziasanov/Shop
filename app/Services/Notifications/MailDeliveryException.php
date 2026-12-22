<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Support\PiiMask;
use Exception;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

/**
 * An error as it may be stored or logged, with every email address masked (NF-15, D-226). The mail transport and the
 * address parser quote the recipient in their messages.
 *
 * The one place where this happens for every mail path (queued mailables, jobs that send, queued notifications):
 * the exception handler (`bootstrap/app.php`, the log) and `SanitizingFailedJobProvider` (`failed_jobs`). Senders
 * throw their errors as they are and do not rewrite them.
 *
 * The original is not chained (its message would be printed as «Next …»), and the copied trace has no arguments:
 * PHP prints the first characters of string arguments, such as `RCPT TO:<name@…`.
 */
final class MailDeliveryException extends RuntimeException
{
    /**
     * A mailer or MIME error (also a wrapped one) is replaced in any mode. With `$anyAddress` so is any other error
     * whose message quotes an address. Everything else is returned unchanged.
     */
    public static function sanitize(Throwable $e, bool $anyAddress = false): Throwable
    {
        $messages = [];
        $replace = false;

        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            $masked = PiiMask::scrubEmails($error->getMessage());
            $replace = $replace
                || $error instanceof MailerException
                || $error instanceof MimeException
                || ($anyAddress && $masked !== $error->getMessage());
            // An already sanitized error carries its class name in the message.
            $messages[] = $error instanceof self ? $masked : $error::class.': '.$masked;
        }

        if (! $replace || $e instanceof self) {
            return $e;
        }

        $sanitized = new self(implode('; caused by ', $messages));

        foreach (['file' => $e->getFile(), 'line' => $e->getLine()] as $property => $value) {
            (new ReflectionProperty(RuntimeException::class, $property))->setValue($sanitized, $value);
        }

        (new ReflectionProperty(Exception::class, 'trace'))->setValue($sanitized, array_map(
            fn (array $frame): array => array_diff_key($frame, ['args' => true]),
            $e->getTrace(),
        ));

        return $sanitized;
    }
}
