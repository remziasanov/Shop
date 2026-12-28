<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CookieConsentAction;
use App\Enums\CookieConsentChannel;
use App\Enums\CookieConsentSource;
use Database\Factories\CookieConsentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * CK-14: one choice of a visitor. Only added.
 *
 * @property int|null $customer_id
 * @property bool $analytics
 * @property bool $marketing
 * @property CookieConsentAction $action
 * @property CookieConsentSource $source
 * @property CookieConsentChannel $channel
 * @property string $text_hash
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon|null $created_at
 */
class CookieConsent extends Model
{
    /** @use HasFactory<CookieConsentFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['customer_id', 'analytics', 'marketing', 'action', 'source', 'channel', 'text_hash', 'ip', 'user_agent', 'created_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'analytics' => 'boolean',
            'marketing' => 'boolean',
            'action' => CookieConsentAction::class,
            'source' => CookieConsentSource::class,
            'channel' => CookieConsentChannel::class,
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
