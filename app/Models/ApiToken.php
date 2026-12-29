<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ApiTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * API-02: an API token. Only its SHA-256 hash is stored; the value is shown once. Written by the token service only.
 *
 * @property int $id
 * @property string $name
 * @property string $token_prefix
 * @property string $token_hash
 * @property list<string> $abilities
 * @property list<string>|null $allowed_ips
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $last_used_at
 * @property CarbonInterface|null $revoked_at
 * @property CarbonInterface|null $expiry_notified_at
 * @property int|null $created_by_user_id
 */
#[Fillable(['name', 'abilities', 'allowed_ips', 'expires_at'])]
#[Hidden(['token_hash'])]
class ApiToken extends Model
{
    /** @use HasFactory<ApiTokenFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'allowed_ips' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
            'created_by_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<ApiRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(ApiRequest::class);
    }
}
