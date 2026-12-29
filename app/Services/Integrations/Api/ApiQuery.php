<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

/**
 * Query parameters of the read routes; a bad one answers 422 naming it.
 */
final class ApiQuery
{
    /** A parameter as a string; null when absent or empty. */
    public static function string(Request $request, string $name): ?string
    {
        $value = $request->query->all()[$name] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ApiException::invalid([$name => 'value']);
        }

        return $value;
    }

    public static function limit(Request $request, int $default, int $max): int
    {
        $value = self::string($request, 'limit');

        if ($value === null) {
            return $default;
        }

        if (preg_match('/\A\d{1,4}\z/', $value) !== 1 || (int) $value < 1 || (int) $value > $max) {
            throw ApiException::invalid(['limit' => 'limit']);
        }

        return (int) $value;
    }

    /** ISO 8601 (a date, or a date and time with an optional offset) as a moment in the application time zone. */
    public static function date(Request $request, string $name): ?CarbonImmutable
    {
        $value = self::string($request, $name);

        if ($value === null) {
            return null;
        }

        // An unencoded «+03:00» arrives as « 03:00».
        $value = (string) preg_replace('/ (\d{2}:?\d{2})\z/', '+$1', $value);

        if (preg_match('/\A\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:?\d{2})?)?\z/', $value) !== 1) {
            throw ApiException::invalid([$name => 'date']);
        }

        try {
            $zone = (string) config('app.timezone');

            return CarbonImmutable::parse($value, $zone)->setTimezone($zone);
        } catch (Throwable) {
            throw ApiException::invalid([$name => 'date']);
        }
    }
}
