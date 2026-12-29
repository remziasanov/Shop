<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WebhookDisableReason;
use Carbon\CarbonInterface;
use Database\Factories\WebhookEndpointFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WH-02: an address that receives webhooks. The address and the secrets are stored encrypted and written only by
 * the webhook services, so they are not mass assignable.
 *
 * @property int $id
 * @property string $name
 * @property string $url
 * @property string $url_host
 * @property string $secret
 * @property string|null $previous_secret
 * @property CarbonInterface|null $previous_secret_until
 * @property list<string> $events
 * @property list<string> $request_types
 * @property bool $with_contacts
 * @property bool $is_active
 * @property int $failures_in_row
 * @property int $slow_in_row
 * @property int $failures_since_success
 * @property CarbonInterface|null $failing_since
 * @property int $pause_step
 * @property CarbonInterface|null $paused_until
 * @property CarbonInterface|null $disabled_at
 * @property WebhookDisableReason|null $disabled_reason
 * @property CarbonInterface|null $last_success_at
 * @property CarbonInterface|null $last_failure_at
 * @property int|null $created_by_user_id
 */
#[Fillable(['name', 'events', 'request_types', 'is_active'])]
#[Hidden(['url', 'secret', 'previous_secret'])]
class WebhookEndpoint extends Model
{
    /** @use HasFactory<WebhookEndpointFactory> */
    use HasFactory;

    /** Column defaults, so a new model reads them before it is reloaded. */
    protected $attributes = ['with_contacts' => false, 'is_active' => true, 'failures_in_row' => 0, 'slow_in_row' => 0, 'failures_since_success' => 0, 'pause_step' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'url' => 'encrypted',
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_until' => 'datetime',
            'events' => 'array',
            'request_types' => 'array',
            'with_contacts' => 'boolean',
            'is_active' => 'boolean',
            'failures_in_row' => 'integer',
            'slow_in_row' => 'integer',
            'failures_since_success' => 'integer',
            'failing_since' => 'datetime',
            'pause_step' => 'integer',
            'paused_until' => 'datetime',
            'disabled_at' => 'datetime',
            'disabled_reason' => WebhookDisableReason::class,
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'created_by_user_id' => 'integer',
        ];
    }

    /**
     * The decrypted address and the secrets that sign now (two for a day after a rotation).
     *
     * @return array{0: string, 1: list<string>}
     *
     * @throws DecryptException when the application key has changed (NF-177)
     */
    public function credentials(): array
    {
        $url = (string) $this->getAttribute('url');
        $secrets = [(string) $this->getAttribute('secret')];

        if ($this->previous_secret_until !== null && $this->previous_secret_until->isFuture() && $this->getAttribute('previous_secret') !== null) {
            $secrets[] = (string) $this->getAttribute('previous_secret');
        }

        return [$url, $secrets];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
