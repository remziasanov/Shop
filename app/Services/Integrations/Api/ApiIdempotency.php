<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\ApiIdempotencyState;
use App\Models\ApiIdempotencyKey;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * API-10: `Idempotency-Key` of a write request, kept in the database (not in the cache). The row is inserted before the
 * rows are processed. The same key with another body is a conflict, an unfinished one is `in_progress` (after 10 minutes
 * it counts as broken off and the request is processed again: writes take absolute values only), a finished one answers
 * the stored response without writing.
 */
final class ApiIdempotency
{
    public const MAX_KEY = 64;

    public const STALE_MINUTES = 10;

    /**
     * @return array{id: int, response: string|null, status: int|null} `response` set: answer it without processing
     *
     * @throws ApiException 409
     */
    public function begin(int $tokenId, string $key, string $bodyHash): array
    {
        try {
            $row = ApiIdempotencyKey::query()->create([
                'api_token_id' => $tokenId,
                'key' => $key,
                'body_sha256' => $bodyHash,
                'state' => ApiIdempotencyState::Processing,
                'created_at' => now(),
            ]);

            return ['id' => $row->id, 'response' => null, 'status' => null];
        } catch (UniqueConstraintViolationException) {
            $row = ApiIdempotencyKey::query()->where('api_token_id', $tokenId)->where('key', $key)->firstOrFail();
        }

        if (! hash_equals($row->body_sha256, $bodyHash)) {
            throw new ApiException(409, 'idempotency_key_reused');
        }

        if ($row->state === ApiIdempotencyState::Done) {
            return ['id' => $row->id, 'response' => (string) $row->response, 'status' => (int) $row->status];
        }

        $claimed = $row->created_at->greaterThan(now()->subMinutes(self::STALE_MINUTES)) ? 0
            : ApiIdempotencyKey::query()->whereKey($row->id)->where('created_at', $row->created_at)->toBase()->update(['created_at' => now()]);

        if ($claimed !== 1) {
            throw new ApiException(409, 'in_progress');
        }

        return ['id' => $row->id, 'response' => null, 'status' => null];
    }

    public function complete(int $id, string $response, int $status): void
    {
        ApiIdempotencyKey::query()->whereKey($id)->toBase()
            ->update(['state' => ApiIdempotencyState::Done->value, 'response' => $response, 'status' => $status]);
    }
}
