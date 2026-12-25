<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use Throwable;

/**
 * Reads the reply of the mail server from the message of the transport error (ML-07).
 *
 * The wording of servers cannot be listed in full, so a wrong guess must be cheap: a limit taken for a bad address is
 * the harmful one (it fails rows and marks customers). Therefore limit and policy wording wins unless the reply clearly
 * speaks about the mailbox, and `MarketingPause` stops a run of refusals whatever they say.
 */
final class MailFailureClassifier
{
    /** Outside RCPT TO only these codes with such wording are a limit. */
    private const LIMIT_CODES = [421, 450, 451, 452, 550, 554];

    private const LIMIT_WORDS = '/limit|too many|\brate\b|quota|exceed|policy|spam|throttl|block|blacklist|blocklist|reputation|unauthenticated|лимит|превыш|слишком|заблокир|спам|квот/iu';

    /** The reply names the mailbox or its owner. */
    private const MAILBOX_WORDS = '/mailbox|user|recipient|address|account|does not exist|ящик|получател|адрес|не существует/iu';

    /** The reply is about us: the sender, its host or what it sends. */
    private const SENDER_WORDS = '/sender|relay|authenticat|your (account|ip|host|domain)|client host|\bip\b|sending|\bsent\b|send limit|daily|hourly|per (hour|day|minute)|outgoing|customer|messages? (limit|quota)|limit of (messages|mails|emails)|too many (messages|mails|emails|connections|recipients)|emails per|\bspam\b|spamhaus|blacklist|blocklist|reputation|отправ|в час|в сутки|писем|сообщен|спам/iu';

    public function classify(Throwable $e): MailFailure
    {
        $message = $e->getMessage();

        if (preg_match('/but got code "(\d{3})"/', $message, $m) !== 1 && preg_match('/^(\d{3})[ -]/', $message, $m) !== 1) {
            return preg_match('/could not be established|unable to connect|connection refused|failed to authenticate/i', $message) === 1
                ? MailFailure::Temporary
                : MailFailure::Ambiguous;
        }

        $code = (int) $m[1];

        if ($code < 400) {
            return MailFailure::Ambiguous;
        }

        // Only the words of the server, without what Symfony expected.
        $reply = preg_match('/with message "(.*)"\.?\s*$/s', $message, $quoted) === 1 ? $quoted[1] : $message;
        // Symfony expects «250/251/252» only for RCPT TO.
        $atRecipient = str_contains($message, '"250/251/252"');
        $limit = preg_match(self::LIMIT_WORDS, $reply) === 1;
        $sender = preg_match(self::SENDER_WORDS, $reply) === 1;
        $mailbox = $atRecipient && ! $sender && preg_match(self::MAILBOX_WORDS, $reply) === 1;

        if ($code < 500) {
            // A full or greylisted mailbox is retried for this address only, never a reason to stop everything.
            if ($mailbox || preg_match('/gr[ae]ylist/i', $reply) === 1) {
                return MailFailure::Server;
            }

            return $limit && in_array($code, self::LIMIT_CODES, true) ? MailFailure::Limit : MailFailure::Server;
        }

        if ($mailbox) {
            return MailFailure::Recipient;
        }

        if ($atRecipient) {
            // A final refusal of RCPT TO with no wording we know is taken for a bad address.
            return match (true) {
                $limit => MailFailure::Limit,
                $sender => MailFailure::Server,
                default => MailFailure::Recipient,
            };
        }

        return $limit && in_array($code, self::LIMIT_CODES, true) ? MailFailure::Limit : MailFailure::Server;
    }
}
