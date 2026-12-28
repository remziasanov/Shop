<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ApiRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * API-12: one line of the API request journal. No bodies, tokens, SKUs or customer data.
 *
 * @property int $id
 * @property int|null $api_token_id
 * @property string $method
 * @property string|null $route
 * @property int $status
 * @property int|null $items
 * @property int|null $changed
 * @property int $duration_ms
 * @property string|null $ip
 * @property CarbonInterface $created_at
 */
#[Fillable(['api_token_id', 'method', 'route', 'status', 'items', 'changed', 'duration_ms', 'ip', 'created_at'])]
class ApiRequest extends Model
{
    /** @use HasFactory<ApiRequestFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_token_id' => 'integer',
            'status' => 'integer',
            'items' => 'integer',
            'changed' => 'integer',
            'duration_ms' => 'integer',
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
