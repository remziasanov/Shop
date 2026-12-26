<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CertificateOperation;
use Carbon\CarbonInterface;
use Database\Factories\GiftCertificateTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One row of the certificate journal (GC-04): append-only, written by CertificateLedger only.
 *
 * @property int $id
 * @property int $gift_certificate_id
 * @property CertificateOperation $kind
 * @property string $amount signed
 * @property string $balance_after
 * @property int|null $order_id
 * @property int|null $order_return_id
 * @property int|null $user_id
 * @property string|null $comment
 * @property CarbonInterface $created_at
 * @property-read GiftCertificate $certificate
 * @property-read Order|null $order
 * @property-read OrderReturn|null $orderReturn
 * @property-read User|null $user
 */
class GiftCertificateTransaction extends Model
{
    /** @use HasFactory<GiftCertificateTransactionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['gift_certificate_id', 'kind', 'amount', 'balance_after', 'order_id', 'order_return_id', 'user_id', 'comment', 'created_at'];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('The certificate journal is append-only (GC-04).');
        });
        static::deleting(function (): never {
            throw new LogicException('The certificate journal is append-only (GC-04).');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CertificateOperation::class,
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<GiftCertificate, $this>
     */
    public function certificate(): BelongsTo
    {
        return $this->belongsTo(GiftCertificate::class, 'gift_certificate_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<OrderReturn, $this>
     */
    public function orderReturn(): BelongsTo
    {
        return $this->belongsTo(OrderReturn::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
