<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;

/**
 * AN-10: whether an address opens something on its own. A UUID in the path or in the query does; the response headers
 * ({@see SecurityHeaders}) and the Metrika counter use the same rule.
 */
final class SecretAddress
{
    public static function holdsUuid(Request $request): bool
    {
        return preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', rawurldecode($request->getRequestUri())) === 1;
    }
}
