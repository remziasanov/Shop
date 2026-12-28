<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CookieConsentTextFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CK-14: the banner and category texts a visitor saw, keyed by their hash.
 *
 * @property string $hash
 * @property string $body JSON text
 */
class CookieConsentText extends Model
{
    /** @use HasFactory<CookieConsentTextFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['hash', 'body', 'created_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
