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

    /**
     * A row for bulk inserts (FD-19), which skip the model events that fill the hash and the time.
     *
     * @return array{path: string, path_hash: string, attempts: int, is_queued: bool, created_at: string}
     */
    public static function rowFor(string $path): array
    {
        return [
            'path' => $path,
            'path_hash' => self::hashPath($path),
            'attempts' => 0,
            'is_queued' => true,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ];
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
