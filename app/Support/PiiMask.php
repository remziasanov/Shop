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
        // Plain string functions, not a regex: the result must not depend on the PCRE version or its JIT stack.
        $text = self::maskParserQuotes($text);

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
     * `Could not parse "{value}" to a …` and `Email "{value}" does not comply …`: the whole quoted value is masked.
     */
    private static function maskParserQuotes(string $text): string
    {
        foreach (['Could not parse "', 'Email "'] as $prefix) {
            $offset = 0;

            while (($start = strpos($text, $prefix, $offset)) !== false) {
                $valueStart = $start + strlen($prefix);
                $offset = $valueStart;

                if ($start > 0 && ctype_alnum($text[$start - 1])) {
                    continue;
                }

                $end = self::parserQuoteEnd($text, $valueStart);

                if ($end === null) {
                    continue;
                }

                $value = substr($text, $valueStart, $end - $valueStart);

                if (! str_contains($value, '@') || strpbrk($value, "\r\n") !== false) {
                    continue;
                }

                $masked = self::email($value);
                $text = substr($text, 0, $valueStart).$masked.substr($text, $end);
                $offset = $valueStart + strlen($masked);
            }
        }

        return $text;
    }

    /**
     * The position of the quote that closes the parser value, at most 641 bytes on (two parts of 320 and the `@`).
     */
    private static function parserQuoteEnd(string $text, int $from): ?int
    {
        $ends = [];

        foreach (['" to a ', '" does not comply'] as $closing) {
            $position = strpos($text, $closing, $from);

            if ($position !== false && $position - $from <= 641) {
                $ends[] = $position;
            }
        }

        return $ends === [] ? null : min($ends);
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
