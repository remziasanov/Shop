<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApiIdempotencyState;
use Carbon\CarbonInterface;
use Database\Factories\ApiIdempotencyKeyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * API-10: the stored answer of a write request with an Idempotency-Key.
 *
 * @property int $id
 * @property int $api_token_id
 * @property string $key
 * @property string $body_sha256
 * @property ApiIdempotencyState $state
 * @property string|null $response
 * @property int|null $status
 * @property CarbonInterface $created_at
 */
#[Fillable(['api_token_id', 'key', 'body_sha256', 'state', 'response', 'status', 'created_at'])]
class ApiIdempotencyKey extends Model
{
    /** @use HasFactory<ApiIdempotencyKeyFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_token_id' => 'integer',
            'state' => ApiIdempotencyState::class,
            'status' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ApiToken, $this>
     */
    public function token(): BelongsTo
    {
        return $this->belongsTo(ApiToken::class, 'api_token_id');
    }
}
