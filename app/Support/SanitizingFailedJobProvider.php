<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Notifications\MailDeliveryException;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;

/**
 * The `failed_jobs` store without bound values and email addresses (NF-15, D-206, D-226).
 *
 * The queue records `(string) $exception` of the ORIGINAL exception (the exception handler is not involved), and a
 * QueryException message contains the bound values (names, phones, e-mails) while a mailer error quotes the recipient.
 * A mail error is masked in any mode. With APP_DEBUG off a QueryException is replaced by its sanitized form, the same
 * rule as for the log, and addresses in any other error are masked too.
 *
 * The `payload` column is stored as is: the queued job needs its recipient to be retried.
 */
final class SanitizingFailedJobProvider extends DatabaseUuidFailedJobProvider
{
    public function log($connection, $queue, $payload, $exception)
    {
        $debug = (bool) config('app.debug');

        // Also an exception that wraps a QueryException (a ViewException repeats the query text with values).
        if (! $debug) {
            $exception = SanitizedQueryException::sanitize($exception);
        }

        return parent::log($connection, $queue, $payload, MailDeliveryException::sanitize($exception, anyAddress: ! $debug));
    }
}
