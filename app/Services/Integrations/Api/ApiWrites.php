<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * API-07, API-08, API-10: the common frame of a write request: the body `{"items": [...]}`, one write request of a token
 * at a time, the Idempotency-Key and the processing budget.
 */
final class ApiWrites
{
    public const MAX_ROWS = 200;

    private const LOCK_SECONDS = 120;

    /** The stored answer must fit the TEXT column. */
    private const MAX_STORED_BYTES = 65535;

    public function __construct(private readonly ApiIdempotency $idempotency) {}

    /**
     * @param  Closure(list<mixed>, ApiWriteBudget): ApiWriteResult  $process
     */
    public function run(Request $request, ApiToken $token, Closure $process): JsonResponse
    {
        $rows = $this->rows($request);
        $key = (string) $request->headers->get('Idempotency-Key', '');

        if (strlen($key) > ApiIdempotency::MAX_KEY) {
            throw ApiException::invalid(['Idempotency-Key' => 'key']);
        }

        $request->attributes->set('api_items', count($rows));
        $request->attributes->set('api_changed', 0);
        $lock = Cache::lock('api-write:'.$token->id, self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new ApiException(429, 'write_in_progress', ['Retry-After' => '5']);
        }

        try {
            $record = $key === '' ? null
                : $this->idempotency->begin($token->id, $key, hash('sha256', ($request->route()?->getName() ?? '')."\n".$request->getContent()));

            if ($record !== null && $record['response'] !== null) {
                return ApiResponses::stored($record['response'], (int) $record['status']);
            }

            $budget = app(ApiWriteBudget::class);
            $budget->start();
            $result = $process($rows, $budget);
            $request->attributes->set('api_changed', $result->changed);
            $response = ApiResponses::json($result->body());

            if ($record !== null) {
                $stored = (string) $response->getContent();

                if (strlen($stored) > self::MAX_STORED_BYTES) {
                    // Only the SKUs are dropped: `rest` and any other field of the answer are replayed too.
                    $short = ['items' => array_map(fn (array $item): array => ['result' => $item['result']], $result->items)] + $result->body();
                    $stored = (string) ApiResponses::json($short)->getContent();
                }

                $this->idempotency->complete($record['id'], $stored, 200);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * The raw body is read, not the input: global middleware trims strings and turns empty ones into null.
     *
     * @return list<mixed>
     */
    private function rows(Request $request): array
    {
        $body = json_decode($request->getContent(), false, 32);

        if (! is_object($body)) {
            throw new ApiException(400, 'invalid_json');
        }

        $items = $body->items ?? null;

        if (! is_array($items) || $items === []) {
            throw ApiException::invalid(['items' => 'items']);
        }

        if (count($items) > self::MAX_ROWS) {
            throw ApiException::invalid(['items' => 'items_max']);
        }

        return array_values($items);
    }
}
