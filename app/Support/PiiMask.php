<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Masks personal data for logs and error reports (NF-15): phone `+7******4567`, email `i***@example.ru`.
 */
final class PiiMask
{
    public static function phone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        if ($digits === '') {
            return '';
        }

        $plus = str_starts_with(trim((string) $phone), '+') ? '+' : '';

        if (strlen($digits) <= 4) {
            return $plus.str_repeat('*', strlen($digits));
        }

        $prefix = $plus !== '' ? substr($digits, 0, 1) : '';

        return $plus.$prefix.str_repeat('*', max(strlen($digits) - 4 - strlen($prefix), 0)).substr($digits, -4);
    }

    /**
     * Masks phone-like digit runs (6+ digits, optional separators) inside free text such as a provider message.
     */
    public static function digitRuns(string $text): string
    {
        return preg_replace_callback('/\+?\d[\d\s().-]{4,}\d/u', fn (array $m): string => strlen(preg_replace('/\D+/', '', $m[0]) ?? '') >= 7 ? self::phone($m[0]) : $m[0], $text) ?? $text;
    }

    /**
     * Masks every email address inside free text (exception messages of the mailer, SMTP replies).
     */
    public static function scrubEmails(string $text): string
    {
        // The address parser quotes the whole refused value, which may hold spaces (RfcComplianceException and co).
        $text = preg_replace_callback('/\b(Email|Could not parse) "([^\r\n]*?@[^\r\n]*?)"(?= does not comply| to a )/', fn (array $m): string => $m[1].' "'.self::email($m[2]).'"', $text) ?? $text;

        // A quoted local part, or a plain one: an apostrophe may stand inside it but does not start it.
        $pattern = '/(?:"[^"\r\n<>@]*"|[^\s<>"\',;:()\[\]@][^\s<>",;:()\[\]@]*)@[^\s<>"\',;:()\[\]]+/';
        $mask = fn (array $m): string => self::email(rtrim($m[0], '.'));

        // A server reply may hold bytes that are not UTF-8: the `u` mode fails on them, the byte mode still masks.
        return preg_replace_callback($pattern.'u', $mask, $text) ?? preg_replace_callback($pattern, $mask, $text) ?? '';
    }

    public static function email(?string $email): string
    {
        $email = trim((string) $email);

        if ($email === '') {
            return '';
        }

        $at = strrpos($email, '@');

        if ($at === false || $at === 0) {
            return mb_substr($email, 0, 1).'***';
        }

        return mb_substr($email, 0, 1).'***'.substr($email, $at);
    }
}
