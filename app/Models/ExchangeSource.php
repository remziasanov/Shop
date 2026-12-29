<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExchangeFormat;
use App\Enums\ExchangeMissingUnits;
use App\Enums\ExchangePauseReason;
use App\Enums\ExchangeSchedule;
use App\Enums\ExchangeSourceKind;
use Carbon\CarbonInterface;
use Database\Factories\ExchangeSourceFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * IX-02: a source of the automatic import. The address and the authorization header are stored encrypted and written
 * by the source service only.
 *
 * @property int $id
 * @property string $name
 * @property string $code
 * @property ExchangeSourceKind $kind
 * @property string|null $url
 * @property string|null $url_host
 * @property string|null $auth_header_name
 * @property string|null $auth_header_value
 * @property ExchangeFormat $format
 * @property array<string, mixed>|null $mapping
 * @property array<string, mixed>|null $options
 * @property list<string>|null $mapping_headers
 * @property ExchangeSchedule $schedule
 * @property int|null $daily_at
 * @property ExchangeMissingUnits $missing_units
 * @property bool $is_active
 * @property CarbonInterface|null $last_checked_at
 * @property CarbonInterface|null $last_changed_at
 * @property string|null $last_etag
 * @property string|null $last_sha256
 * @property int $failures_in_row
 * @property CarbonInterface|null $paused_at
 * @property ExchangePauseReason|null $pause_reason
 */
#[Fillable(['name', 'code', 'kind', 'format', 'mapping', 'options', 'mapping_headers', 'schedule', 'daily_at', 'missing_units', 'is_active'])]
#[Hidden(['url', 'auth_header_value'])]
class ExchangeSource extends Model
{
    /** @use HasFactory<ExchangeSourceFactory> */
    use HasFactory;

    protected $attributes = ['schedule' => 'hourly', 'missing_units' => 'keep', 'is_active' => true, 'failures_in_row' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ExchangeSourceKind::class,
            'url' => 'encrypted',
            'auth_header_value' => 'encrypted',
            'format' => ExchangeFormat::class,
            'mapping' => 'array',
            'options' => 'array',
            'mapping_headers' => 'array',
            'schedule' => ExchangeSchedule::class,
            'daily_at' => 'integer',
            'missing_units' => ExchangeMissingUnits::class,
            'is_active' => 'boolean',
            'last_checked_at' => 'datetime',
            'last_changed_at' => 'datetime',
            'failures_in_row' => 'integer',
            'paused_at' => 'datetime',
            'pause_reason' => ExchangePauseReason::class,
        ];
    }

    /**
     * The address and the value of the authorization header of a URL source.
     *
     * @return array{0: string, 1: string|null}
     *
     * @throws DecryptException when the APP_KEY changed
     */
    public function credentials(): array
    {
        return [(string) $this->url, $this->auth_header_name === null ? null : $this->auth_header_value];
    }

    /** False when the address or the header cannot be decrypted (NF-177). */
    public function isReadable(): bool
    {
        try {
            $this->credentials();

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * @return HasMany<ExchangeRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(ExchangeRun::class);
    }

    /**
     * @return HasMany<Import, $this>
     */
    public function imports(): HasMany
    {
        return $this->hasMany(Import::class);
    }
}
