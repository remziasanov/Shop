<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use Carbon\CarbonInterface;
use Database\Factories\MarketingConsentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the append-only consent journal (SB-05). Written by App\Services\Marketing\ConsentService only.
 *
 * @property int $id
 * @property int $customer_id
 * @property string $email_key
 * @property MarketingChannel $channel
 * @property MarketingConsentAction $action
 * @property MarketingConsentSource $source
 * @property int|null $consent_text_id
 * @property string|null $ip
 * @property string|null $user_agent
 * @property int|null $user_id
 * @property int|null $marketing_message_id
 * @property string|null $reason
 * @property CarbonInterface|null $created_at
 * @property-read MarketingConsentText|null $consentText
 */
class MarketingConsent extends Model
{
    /** @use HasFactory<MarketingConsentFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'customer_id',
        'email_key',
        'channel',
        'action',
        'source',
        'consent_text_id',
        'ip',
        'user_agent',
        'user_id',
        'marketing_message_id',
        'reason',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'channel' => MarketingChannel::class,
            'action' => MarketingConsentAction::class,
            'source' => MarketingConsentSource::class,
            'consent_text_id' => 'integer',
            'user_id' => 'integer',
            'marketing_message_id' => 'integer',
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

    /**
     * @return BelongsTo<MarketingConsentText, $this>
     */
    public function consentText(): BelongsTo
    {
        return $this->belongsTo(MarketingConsentText::class, 'consent_text_id');
    }
}
