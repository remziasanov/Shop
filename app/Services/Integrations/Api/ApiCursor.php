<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

/**
 * API-06, API-07: an opaque keyset cursor (base64url of its parts).
 */
final class ApiCursor
{
    /**
     * @param  list<string|int>  $parts
     */
    public static function encode(array $parts): string
    {
        return rtrim(strtr(base64_encode(implode('|', $parts)), '+/', '-_'), '=');
    }

    /**
     * @return list<string>|null null: not a cursor of this API
     */
    public static function decode(string $cursor, int $parts): ?array
    {
        if ($cursor === '' || strlen($cursor) > 200 || preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        $values = $decoded === false ? [] : explode('|', $decoded);

        return count($values) === $parts ? $values : null;
    }
}
