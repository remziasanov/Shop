<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use SensitiveParameter;

/**
 * WH-05, D-396: `v1=` + hex HMAC-SHA256 of "timestamp.body" on the secret of the address; during a rotation two of them,
 * the new one first.
 */
final class WebhookSigner
{
    /**
     * @param  list<string>  $secrets
     */
    public static function header(#[SensitiveParameter] array $secrets, int $timestamp, string $body): string
    {
        return implode(',', array_map(
            static fn (string $secret): string => 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret),
            $secrets,
        ));
    }

    public static function newSecret(): string
    {
        return 'whsec_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
