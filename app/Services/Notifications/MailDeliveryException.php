<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Support\PiiMask;
use Exception;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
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
     * The text without addresses: the known recipients first, then anything that looks like an address. Without
     * `$dotless` a name after `@` needs a dot, so that `Controller@method` stays.
     */
    public static function mask(string $text, bool $dotless = true): string
    {
        return PiiMask::scrubEmails(app(MailRecipients::class)->mask($text), $dotless);
    }

    /**
     * A mail error (also a wrapped one) is replaced by this class in any mode. With `$anyAddress` any other error
     * whose message quotes an address is replaced by a `ScrubbedException`. Everything else is returned unchanged.
     */
    public static function sanitize(Throwable $e, bool $anyAddress = false): Throwable
    {
        if ($e instanceof self || $e instanceof ScrubbedException) {
            return $e;
        }

        $mail = false;

        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            // Other MIME errors are not about mail (the type guessers of uploads) unless they quote an address.
            $mail = $mail
                || $error instanceof MailerException
                || $error instanceof RfcComplianceException
                || ($error instanceof MimeException && self::mask($error->getMessage()) !== $error->getMessage());
        }

        $messages = [];
        $quoted = false;

        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            $masked = self::mask($error->getMessage(), dotless: $mail);
            $quoted = $quoted || $masked !== $error->getMessage();
            // An already sanitized error carries its class name in the message.
            $messages[] = $error instanceof self ? $masked : explode("\0", $error::class)[0].': '.$masked;
        }

        if (! $mail && ! ($anyAddress && $quoted)) {
            return $e;
        }

        $message = implode('; caused by ', $messages);
        $sanitized = $mail ? new self($message) : new ScrubbedException($message);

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
