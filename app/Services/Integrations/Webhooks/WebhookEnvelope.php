<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookEvent;
use DateTimeInterface;

/**
 * WH-04: the body of a message, version 1.
 */
final class WebhookEnvelope
{
    public const VERSION = 1;

    /** WH-04: a body is at most 256 KB; a longer order sends its first lines only. */
    public const MAX_BYTES = 262144;

    public const MAX_ITEMS = 500;

    /**
     * @param  array<string, mixed>  $data
     */
    public static function encode(string $uuid, WebhookEvent $event, array $data): string
    {
        return (string) json_encode([
            'id' => $uuid,
            'event' => $event->value,
            'created_at' => now()->format(DateTimeInterface::ATOM),
            'api_version' => self::VERSION,
            'shop' => (string) config('app.url'),
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Whether a stored body carries the customer block (NF-178). */
    public static function hasContacts(?string $body): bool
    {
        if ($body === null) {
            return false;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) && isset($decoded['data']['customer']);
    }
}
