<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\MarketingConsentTextFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A version of the consent wording (SB-08): never changed, never deleted.
 *
 * @property int $id
 * @property string $label
 * @property int|null $page_id
 * @property string|null $page_hash
 * @property CarbonInterface|null $created_at
 */
class MarketingConsentText extends Model
{
    /** @use HasFactory<MarketingConsentTextFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'label',
        'page_id',
        'page_hash',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
