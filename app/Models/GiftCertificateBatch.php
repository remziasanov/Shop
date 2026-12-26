<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CertificateBasis;
use App\Enums\CertificateBatchStatus;
use Carbon\CarbonInterface;
use Database\Factories\GiftCertificateBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A batch of certificates (GC-06). `issued` is the progress of the job.
 *
 * @property int $id
 * @property string $name
 * @property int $count
 * @property string $amount
 * @property CarbonInterface|null $expires_at
 * @property CertificateBasis $basis
 * @property string $reason
 * @property CertificateBatchStatus $status
 * @property int $issued
 * @property int|null $issued_by_user_id
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read User|null $issuer
 */
class GiftCertificateBatch extends Model
{
    /** @use HasFactory<GiftCertificateBatchFactory> */
    use HasFactory;

    protected $fillable = ['name', 'count', 'amount', 'expires_at', 'basis', 'reason', 'status', 'issued', 'issued_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'count' => 'integer',
            'amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'basis' => CertificateBasis::class,
            'status' => CertificateBatchStatus::class,
            'issued' => 'integer',
        ];
    }

    /**
     * @return HasMany<GiftCertificate, $this>
     */
    public function certificates(): HasMany
    {
        return $this->hasMany(GiftCertificate::class, 'batch_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }
}
