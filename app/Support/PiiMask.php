<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Masks personal data for logs and error reports (NF-15): phone `+7******4567`, email `i***@example.ru`.
 */
final class PiiMask
{
    private const MAX_TEXT = 65536;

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
     * Masks every email address inside free text (exception messages of the mailer, SMTP replies). With `$dotless`
     * off a name after `@` needs a dot (`Controller@method` stays). `class@anonymous` is never an address.
     */
    public static function scrubEmails(string $text, bool $dotless = true): string
    {
        $text = self::truncate($text);

        if (! str_contains($text, '@')) {
            return $text;
        }

        // The address parser quotes the whole refused value, which may hold spaces (RfcComplianceException and co).
        // Both repetitions are bounded: without the PCRE JIT an open one rescans the line from every `Email "`.
        $text = preg_replace_callback('/\b(Email|Could not parse) "([^\r\n]{0,320}?@[^\r\n]{0,320}?)"(?= does not comply| to a )/', fn (array $m): string => $m[1].' "'.self::email($m[2]).'"', $text) ?? $text;

        // The local part: a quoted string (may hold `@`, `<>`, spaces), or a plain run that may hold comments without
        // spaces and an apostrophe, but does not start with one. `(*SKIP)` never rescans a run that has no `@`.
        $domain = '@(?!anonymous(?![A-Za-z0-9.\-]))([^\s<>"\',;:()\[\]\x00]++)';
        $pattern = '/"(?:[^"\\\\\r\n]|\\\\.){0,128}+"'.$domain
            .'|(?:\([^\s()]*+\)|[^\s<>"\',;:()\[\]@])(?:\([^\s()]*+\)|[^\s<>",;:()\[\]@])*+(?:'.$domain.'|(*SKIP)(*FAIL))/';

        $mask = fn (array $m): string => $dotless || str_contains(rtrim((string) end($m), '.'), '.') ? self::email(rtrim($m[0], '.')) : $m[0];

        // A server reply may hold bytes that are not UTF-8: the `u` mode fails on them, the byte mode still masks.
        return preg_replace_callback($pattern.'u', $mask, $text) ?? preg_replace_callback($pattern, $mask, $text) ?? '';
    }

    /**
     * Error messages are a few kilobytes. A longer one is cut at a space, so that no half of an address stays.
     */
    private static function truncate(string $text): string
    {
        if (strlen($text) <= self::MAX_TEXT) {
            return $text;
        }

        $head = substr($text, 0, self::MAX_TEXT);
        $cut = max((int) strrpos($head, ' '), (int) strrpos($head, "\n"));

        return substr($head, 0, $cut).' [truncated]';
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
