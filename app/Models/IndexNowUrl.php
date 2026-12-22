<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\IndexNowUrlFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An address for IndexNow (FD-17): a path without the domain, waiting to be sent or sent recently.
 *
 * @property int $id
 * @property string $path
 * @property string $path_hash sha1 of the path, unique
 * @property int $attempts
 * @property bool $is_queued waiting to be sent
 * @property CarbonInterface|null $sent_at last successful send, counted by the daily limit (FD-20)
 * @property CarbonInterface|null $created_at
 */
class IndexNowUrl extends Model
{
    /** @use HasFactory<IndexNowUrlFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'indexnow_urls';

    protected $fillable = ['path', 'path_hash', 'attempts', 'is_queued', 'sent_at'];

    public static function hashPath(string $path): string
    {
        return sha1($path);
    }

    protected static function booted(): void
    {
        static::creating(function (IndexNowUrl $url): void {
            if (empty($url->path_hash)) {
                $url->path_hash = self::hashPath($url->path);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'is_queued' => 'boolean',
            'sent_at' => 'datetime',
        ];
    }
}
