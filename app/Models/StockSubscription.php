<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StockSubscriptionChannel;
use App\Services\Customers\EmailNormalizer;
use Carbon\CarbonInterface;
use Database\Factories\StockSubscriptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request to be told once when a product (or variant) is back in stock (BS-04).
 *
 * @property int $id
 * @property int $product_id
 * @property int|null $variant_id
 * @property int $variant_key COALESCE(variant_id, 0), part of the unique index; maintained on save
 * @property int|null $customer_id
 * @property int|null $telegram_account_id
 * @property StockSubscriptionChannel $channel
 * @property string|null $email canonical spelling (EmailNormalizer)
 * @property string $recipient_key see {@see emailKey()} and {@see telegramKey()}
 * @property CarbonInterface $consent_at
 * @property string|null $consent_ip
 * @property CarbonInterface|null $notified_at
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $failed_at closed, but the message could not be delivered
 * @property CarbonInterface|null $created_at
 */
class StockSubscription extends Model
{
    /** @use HasFactory<StockSubscriptionFactory> */
    use HasFactory;

    protected $fillable = [
        'product_id',
        'variant_id',
        'customer_id',
        'telegram_account_id',
        'channel',
        'email',
        'recipient_key',
        'consent_at',
        'consent_ip',
        'notified_at',
        'expires_at',
        'failed_at',
    ];

    protected static function booted(): void
    {
        static::saving(function (StockSubscription $subscription): void {
            $subscription->variant_key = $subscription->variant_id === null ? 0 : (int) $subscription->variant_id;
        });
    }

    /** Prefix of {@see messageKey()}. */
    public const MESSAGE_KEY_PREFIX = 'bis:';

    /**
     * The dedupe key of the message of this request: `bis:{id}:{created at}`. The time is there because MySQL 5.7 may
     * give a new row the id of a deleted one after a restart.
     */
    public function messageKey(): string
    {
        return self::MESSAGE_KEY_PREFIX.$this->id.':'.($this->created_at?->getTimestamp() ?? 0);
    }

    /** The request a message key belongs to; null when it is gone (also when its id has been reused). */
    public static function findByMessageKey(string $key): ?self
    {
        $subscription = self::query()->find((int) substr($key, strlen(self::MESSAGE_KEY_PREFIX)));

        return $subscription?->messageKey() === $key ? $subscription : null;
    }

    /**
     * Marks a closed request whose message never arrived (shown as «Не доставлено»). A waiting one is left alone.
     */
    public static function markUndelivered(int $id): void
    {
        self::query()->whereKey($id)->whereNotNull('notified_at')->whereNull('failed_at')->update(['failed_at' => now()]);
    }

    /**
     * Requests still to be answered: not notified and not expired.
     *
     * @param  Builder<StockSubscription>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('notified_at'))->where($query->qualifyColumn('expires_at'), '>', now());
    }

    /**
     * The recipient key of an e-mail subscription: `e:` and the SHA-256 of the canonical address.
     */
    public static function emailKey(string $email): string
    {
        return 'e:'.hash('sha256', EmailNormalizer::normalizeOrLower($email));
    }

    /**
     * The recipient key of a Telegram subscription (`telegram_accounts.id`).
     */
    public static function telegramKey(int $telegramAccountId): string
    {
        return 't:'.$telegramAccountId;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'variant_key' => 'integer',
            'channel' => StockSubscriptionChannel::class,
            'consent_at' => 'datetime',
            'notified_at' => 'datetime',
            'expires_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<TelegramAccount, $this>
     */
    public function telegramAccount(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class);
    }
}
