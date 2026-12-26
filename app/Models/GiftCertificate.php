<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CertificateBasis;
use App\Enums\GiftCertificateStatus;
use App\Services\Certificates\CertificateCabinet;
use Carbon\CarbonInterface;
use Database\Factories\GiftCertificateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A gift certificate (GC-02, D-341): a means of payment with a balance. The balance, status, expiry and code are
 * written by the certificate services only (nothing of that is fillable); a certificate is never deleted. The code is
 * kept encrypted and found by its hash — neither is serialized or selected by lists ({@see scopeListed()}).
 *
 * @property int $id
 * @property string $number
 * @property string $code_hash
 * @property string $code_encrypted
 * @property string $code_tail
 * @property string $initial_amount
 * @property string $balance
 * @property GiftCertificateStatus $status
 * @property CarbonInterface|null $expires_at
 * @property CertificateBasis $basis
 * @property string $reason
 * @property string|null $sale_amount
 * @property string|null $sale_document
 * @property int|null $customer_id
 * @property string|null $recipient_name
 * @property string|null $recipient_email
 * @property string|null $message
 * @property int|null $batch_id
 * @property int|null $issued_by_user_id
 * @property CarbonInterface|null $blocked_at
 * @property string|null $blocked_reason
 * @property CarbonInterface|null $last_used_at
 * @property CarbonInterface|null $expiry_notified_at
 * @property CarbonInterface|null $sent_at GC-31
 * @property string|null $sent_email
 * @property int $version
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Customer|null $customer
 * @property-read GiftCertificateBatch|null $batch
 * @property-read User|null $issuer
 */
class GiftCertificate extends Model
{
    /** @use HasFactory<GiftCertificateFactory> */
    use HasFactory;

    /** Columns a list may select: everything but the code (NF-153). */
    public const LISTED = [
        'id', 'number', 'code_tail', 'initial_amount', 'balance', 'status', 'expires_at', 'basis', 'reason', 'sale_amount',
        'sale_document', 'customer_id', 'recipient_name', 'recipient_email', 'message', 'batch_id', 'issued_by_user_id',
        'blocked_at', 'blocked_reason', 'last_used_at', 'expiry_notified_at', 'sent_at', 'sent_email', 'version', 'created_at', 'updated_at',
    ];

    protected $fillable = ['recipient_name', 'recipient_email', 'message'];

    protected $hidden = ['code_hash', 'code_encrypted'];

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException('A gift certificate is never deleted (GC-02).');
        });

        // GC-35: the cached «this customer has a certificate» follows the binding.
        static::saved(function (GiftCertificate $certificate): void {
            if ($certificate->wasRecentlyCreated || $certificate->wasChanged('customer_id')) {
                $ids = [$certificate->customer_id, $certificate->getOriginal('customer_id')];
                DB::afterCommit(fn () => CertificateCabinet::forget(...$ids));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'initial_amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'status' => GiftCertificateStatus::class,
            'basis' => CertificateBasis::class,
            'sale_amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'blocked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
            'sent_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @param  Builder<GiftCertificate>  $query
     * @return Builder<GiftCertificate>
     */
    public function scopeListed(Builder $query): Builder
    {
        return $query->select(array_map(fn (string $column): string => 'gift_certificates.'.$column, self::LISTED));
    }

    /**
     * GC-28, GC-33: the liabilities: active certificates within their term and blocked ones (their money waits).
     *
     * @param  Builder<GiftCertificate>  $query
     * @return Builder<GiftCertificate>
     */
    public function scopeOwed(Builder $query): Builder
    {
        return $query->where(fn (Builder $owed): Builder => $owed
            ->where('status', GiftCertificateStatus::Blocked->value)
            ->orWhere(fn (Builder $active): Builder => $active
                ->where('status', GiftCertificateStatus::Active->value)
                ->where(fn (Builder $term): Builder => $term->whereNull('expires_at')->orWhere('expires_at', '>=', now()))));
    }

    public function hasExpired(?CarbonInterface $at = null): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThan($at ?? now());
    }

    /**
     * «••••7KQ2» — all that anyone without the reveal right sees of the code.
     */
    public function maskedCode(): string
    {
        return '••••'.$this->code_tail;
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<GiftCertificateBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(GiftCertificateBatch::class, 'batch_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    /**
     * @return HasMany<GiftCertificateTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(GiftCertificateTransaction::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
