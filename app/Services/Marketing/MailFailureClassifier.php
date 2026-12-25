<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use Throwable;

/**
 * Reads the reply of the mail server from the message of the transport error (ML-07).
 */
final class MailFailureClassifier
{
    private const LIMIT_CODES = [421, 450, 451, 452, 550, 554];

    private const LIMIT_WORDS = '/limit|too many|\brate\b|quota|exceed|policy|spam|throttl|лимит|превыш|слишком/iu';

    private const SENDER_WORDS = '/sender|relay|authenticat|your (account|ip|host|domain)|sending (limit|rate|quota)|rate limit|too many (messages|mails|emails|connections|recipients)|messages? (limit|rate)|\bspam\b|blacklist|blocklist|отправител|лимит отправ|превышен лимит/iu';

    public function classify(Throwable $e): MailFailure
    {
        $message = $e->getMessage();

        if (preg_match('/but got code "(\d{3})"/', $message, $m) === 1 || preg_match('/^(\d{3})[ -]/', $message, $m) === 1) {
            $code = (int) $m[1];

            // Symfony expects «250/251/252» only for RCPT TO. A final refusal there is about this address («over quota»,
            // «denied by policy»), unless the server clearly speaks about us, the sender.
            if ($code >= 500 && str_contains($message, '"250/251/252"') && preg_match(self::SENDER_WORDS, $message) !== 1) {
                return MailFailure::Recipient;
            }

            if (in_array($code, self::LIMIT_CODES, true) && preg_match(self::LIMIT_WORDS, $message) === 1) {
                return MailFailure::Limit;
            }

            return $code >= 400 ? MailFailure::Server : MailFailure::Ambiguous;
        }

        if (preg_match('/could not be established|unable to connect|connection refused|failed to authenticate/i', $message) === 1) {
            return MailFailure::Temporary;
        }

        return MailFailure::Ambiguous;
    }
}
