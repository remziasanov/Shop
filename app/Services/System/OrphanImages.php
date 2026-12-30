<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Services\Media\ImageProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * BL-25: images the shop generated under `blog/`, `collections/` and `home/` that no record and no setting refers to,
 * older than a day (a form writes its files before it saves). Only names the shop itself writes (a random UUID, with the
 * variant suffix of the directory) may be deleted: whatever else lies there was put by hand and stays. A file is kept
 * while its UUID is mentioned anywhere, also percent-encoded or in another case, so one referenced variant keeps its
 * siblings. If the time runs out while reading, nothing is deleted.
 */
final class OrphanImages
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * The names each directory is written with: banners and block images (and their copies, `-large` / `-small` or
     * without a suffix), article covers, collection covers.
     *
     * @var array<string, string> directory => pattern of the file name; group 1 is the UUID
     */
    private const GENERATED = [
        'home' => '/^('.self::UUID.')(?:-(?:1600|800|large|small))?\.(?:webp|jpg)$/D',
        'blog' => '/^('.self::UUID.')-(?:1600|800|480)\.(?:webp|jpg)$/D',
        'collections' => '/^('.self::UUID.')-(?:1600|800)\.(?:webp|jpg)$/D',
    ];

    /** @var array<string, list<string>> table => columns that may mention a file */
    private const REFERENCES = [
        'settings' => ['payload'],
        'pages' => ['content', 'blocks'],
        'categories' => ['description', 'blocks_top', 'blocks_bottom'],
        'blog_posts' => ['cover_path', 'excerpt', 'content', 'blocks'],
        'blog_rubrics' => ['description'],
        'collections' => ['image_path', 'summary', 'description', 'blocks_top', 'blocks_bottom'],
        'menu_items' => ['url'],
        'products' => ['description', 'short_description'],
    ];

    public function purge(float $deadline): int
    {
        $disk = Storage::disk(ImageProcessor::DISK);
        $threshold = now()->subHours(Cleanup::TEMP_HOURS)->getTimestamp();
        $candidates = [];

        foreach (self::GENERATED as $directory => $pattern) {
            foreach ($disk->files($directory) as $path) {
                if (preg_match($pattern, basename($path), $match) === 1) {
                    $candidates[$path] = $match[1];
                }
            }
        }

        if ($candidates === []) {
            return 0;
        }

        $used = $this->used($deadline);

        if ($used === null) {
            return 0;
        }

        $deleted = 0;

        foreach ($candidates as $path => $uuid) {
            if (microtime(true) >= $deadline) {
                break;
            }

            if (! isset($used[$uuid]) && $disk->exists($path) && $disk->lastModified($path) < $threshold && $disk->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @return array<string, true>|null every UUID mentioned, in lower case; null when the time ran out
     */
    private function used(float $deadline): ?array
    {
        $used = [];

        foreach (self::REFERENCES as $table => $columns) {
            if (microtime(true) >= $deadline) {
                return null;
            }

            $query = DB::table($table)->select(['id', ...$columns])->where(function ($query) use ($columns): void {
                foreach ($columns as $column) {
                    // Every UUID has dashes, written as such, as a HTML entity (`&#45;`) or percent-encoded (`%2D`).
                    $wrapped = $query->getGrammar()->wrap($column);
                    $query->orWhere($column, 'like', '%-%')->orWhere($column, 'like', '%&%')
                        // Both cases: MySQL compares a JSON column byte by byte.
                        ->orWhereRaw($wrapped." LIKE ? ESCAPE '!'", ['%!%2d%'])
                        ->orWhereRaw($wrapped." LIKE ? ESCAPE '!'", ['%!%2D%']);
                }
            });

            $finished = $query->chunkById(200, function ($rows) use ($columns, $deadline, &$used): bool {
                foreach ($rows as $row) {
                    foreach ($columns as $column) {
                        if (preg_match_all('/'.self::UUID.'/i', $this->decoded((string) $row->{$column}), $matches) > 0) {
                            foreach ($matches[0] as $uuid) {
                                $used[strtolower($uuid)] = true;
                            }
                        }
                    }
                }

                return microtime(true) < $deadline;
            });

            if (! $finished) {
                return null;
            }
        }

        return $used;
    }

    /** A reference typed into HTML by hand may be written with entities or percent escapes. */
    private function decoded(string $value): string
    {
        return rawurldecode(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
