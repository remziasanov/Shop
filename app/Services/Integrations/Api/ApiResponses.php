<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * API-11: the JSON answers of the API. One error format, without traces, class names, SQL or paths, even with debug on.
 */
final class ApiResponses
{
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($data, $status, $headers, self::FLAGS);
    }

    /** A stored answer of an earlier request (API-10). */
    public static function stored(string $body, int $status): JsonResponse
    {
        return JsonResponse::fromJsonString($body, $status);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $fields
     */
    public static function error(int $status, string $code, array $headers = [], array $fields = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => __('api.errors.'.$code)];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return self::json(['error' => $error], $status, $headers);
    }

    /**
     * The render callback of the exception handler: the API format for `api/*` while the API is on, null otherwise (so
     * the web pages and the «API off» 404 stay as they are).
     */
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        try {
            if (! app(ApiFeatures::class)->enabled()) {
                return null;
            }
        } catch (Throwable) {
            // Settings cannot be read (the database is down): still answer in the API format.
        }

        if ($e instanceof ApiException) {
            return self::error($e->getStatusCode(), $e->errorCode, $e->getHeaders(), $e->fields);
        }

        if ($e instanceof ValidationException) {
            return self::error(422, 'validation_failed', [], array_map(fn (array $messages): string => (string) ($messages[0] ?? ''), $e->errors()));
        }

        if ($e instanceof HttpExceptionInterface) {
            $code = match ($e->getStatusCode()) {
                400 => 'bad_request',
                404 => 'not_found',
                405 => 'method_not_allowed',
                413 => 'payload_too_large',
                429 => 'too_many_requests',
                503 => 'unavailable',
                default => 'request_failed',
            };

            return self::error($e->getStatusCode(), $code, $e->getHeaders());
        }

        return self::error(500, 'server_error');
    }
}
