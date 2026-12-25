<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\MailTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An edited mail text (ET-04); a row exists only after the first edit.
 *
 * @property int $id
 * @property string $key
 * @property string|null $subject
 * @property string|null $intro
 * @property string|null $outro
 * @property string|null $telegram_body
 * @property array<string, string|null>|null $previous
 * @property int|null $updated_by
 * @property int $version
 * @property CarbonInterface|null $fallback_at
 */
class MailTemplate extends Model
{
    /** @use HasFactory<MailTemplateFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1];

    protected $fillable = [
        'key',
        'subject',
        'intro',
        'outro',
        'telegram_body',
        'previous',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'previous' => 'array',
            'updated_by' => 'integer',
            'version' => 'integer',
            'fallback_at' => 'datetime',
        ];
    }
}
