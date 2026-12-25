<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MailingAudience;
use App\Enums\MailingPromoMode;
use App\Enums\MailingStatus;
use App\Enums\MarketingMessageKind;
use Carbon\CarbonInterface;
use Database\Factories\MailingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-off mailing (ML-14). Status, counters and the start marks are written by the services only.
 *
 * @property int $id
 * @property string $name
 * @property string $code
 * @property list<string> $channels
 * @property MailingAudience $audience
 * @property int|null $segment_id
 * @property string|null $subject
 * @property string|null $preheader
 * @property string|null $body
 * @property string|null $telegram_body
 * @property string|null $button_text
 * @property string|null $button_url
 * @property list<int>|null $product_ids
 * @property MailingPromoMode $promo_mode
 * @property int|null $promo_code_id
 * @property array<string, mixed>|null $promo_params
 * @property int $exclude_recent_days
 * @property CarbonInterface|null $scheduled_at
 * @property int $send_days
 * @property MailingStatus $status
 * @property int $recipients_count
 * @property array<string, mixed>|null $totals
 * @property array<string, mixed>|null $prepare_state
 * @property CarbonInterface|null $test_sent_at
 * @property int|null $created_by
 * @property int|null $started_by
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 * @property int $version
 */
class Mailing extends Model
{
    /** @use HasFactory<MailingFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'draft', 'audience' => 'all', 'promo_mode' => 'none', 'send_days' => 7, 'version' => 1];

    protected $fillable = [
        'name',
        'code',
        'channels',
        'audience',
        'segment_id',
        'subject',
        'preheader',
        'body',
        'telegram_body',
        'button_text',
        'button_url',
        'product_ids',
        'promo_mode',
        'promo_code_id',
        'promo_params',
        'exclude_recent_days',
        'scheduled_at',
        'send_days',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'audience' => MailingAudience::class,
            'segment_id' => 'integer',
            'product_ids' => 'array',
            'promo_mode' => MailingPromoMode::class,
            'promo_code_id' => 'integer',
            'promo_params' => 'array',
            'exclude_recent_days' => 'integer',
            'scheduled_at' => 'datetime',
            'send_days' => 'integer',
            'status' => MailingStatus::class,
            'recipients_count' => 'integer',
            'totals' => 'array',
            'prepare_state' => 'array',
            'test_sent_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** The kind of its messages (ML-01). */
    public static function kind(): MarketingMessageKind
    {
        return MarketingMessageKind::Mailing;
    }

    /**
     * @return BelongsTo<CustomerSegment, $this>
     */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(CustomerSegment::class, 'segment_id');
    }
}
