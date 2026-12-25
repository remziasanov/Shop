<?php

declare(strict_types=1);

namespace App\Services\Delivery;

/** NF-131: removes keys and tokens from a text before it is logged, stored or shown to staff. */
final class SecretScrubber
{
    public const MAX_LENGTH = 300;

    /**
     * @param  iterable<mixed>  $secrets
     */
    public static function scrub(string $text, iterable $secrets = []): string
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && mb_strlen($secret) >= 4) {
                $text = str_replace([$secret, rawurlencode($secret), base64_encode($secret)], '***', $text);
            }
        }

        // Anything that looks like a credential, and every query string.
        $text = (string) preg_replace('/\b(Bearer|Basic|Token)\s+[A-Za-z0-9._\-+\/=]{6,}/i', '$1 ***', $text);
        $text = (string) preg_replace('/((?:token|secret|password|key|client_id|client_secret|authorization)["\']?\s*[=:]\s*["\']?)[^"\'&\s,}]+/i', '$1***', $text);
        $text = (string) preg_replace('~(https?://[^\s?"\']+)\?[^\s"\']*~i', '$1', $text);

        return mb_substr(trim($text), 0, self::MAX_LENGTH);
    }
}
