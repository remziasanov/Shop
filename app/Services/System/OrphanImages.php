<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Models\BlogPost;
use App\Services\Collections\CollectionImages;
use App\Services\Media\ImageProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * BL-25: images under `blog/`, `collections/` and `home/` that no record and no setting refers to, older than a day (a
 * form writes its files before it saves). Every place that may hold such a path or an address of one is read first:
 * covers, block columns of all owners, texts and the settings (the home page blocks among them). If the time runs out
 * while reading, nothing is deleted.
 */
final class OrphanImages
{
    private const DIRECTORIES = ['blog', 'collections', 'home'];

    /** @var array<string, list<string>> table => columns that may mention a file */
    private const TEXT_COLUMNS = [
        'settings' => ['payload'],
        'pages' => ['content', 'blocks'],
        'categories' => ['description', 'blocks_top', 'blocks_bottom'],
        'blog_posts' => ['content', 'blocks'],
        'blog_rubrics' => ['description'],
        'collections' => ['description', 'blocks_top', 'blocks_bottom'],
        'products' => ['description', 'short_description'],
    ];

    public function purge(float $deadline): int
    {
        $disk = Storage::disk(ImageProcessor::DISK);
        $threshold = now()->subHours(Cleanup::TEMP_HOURS)->getTimestamp();
        $files = [];

        foreach (self::DIRECTORIES as $directory) {
            foreach ($disk->files($directory) as $path) {
                $files[] = $path;
            }
        }

        if ($files === []) {
            return 0;
        }

        $used = $this->used($deadline);

        if ($used === null) {
            return 0;
        }

        $deleted = 0;

        foreach ($files as $path) {
            if (microtime(true) >= $deadline) {
                break;
            }

            if (! isset($used[$path]) && $disk->exists($path) && $disk->lastModified($path) < $threshold && $disk->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @return array<string, true>|null null when the time ran out
     */
    private function used(float $deadline): ?array
    {
        $used = [];

        DB::table('blog_posts')->whereNotNull('cover_path')->select(['id', 'cover_path'])->chunkById(500, function ($rows) use (&$used): void {
            foreach ($rows as $row) {
                foreach (BlogPost::coverFilesOf((string) $row->cover_path) as $file) {
                    $used[$file] = true;
                }
            }
        });

        DB::table('collections')->whereNotNull('image_path')->select(['id', 'image_path'])->chunkById(500, function ($rows) use (&$used): void {
            foreach ($rows as $row) {
                $used[(string) $row->image_path] = true;
                $used[CollectionImages::large((string) $row->image_path)] = true;
            }
        });

        foreach (self::TEXT_COLUMNS as $table => $columns) {
            $query = DB::table($table)->select(['id', ...$columns])->where(function ($query) use ($columns): void {
                foreach ($columns as $column) {
                    // The directory name is enough: JSON may store the slash as «\/».
                    foreach (self::DIRECTORIES as $directory) {
                        $query->orWhere($column, 'like', '%'.$directory.'%');
                    }
                }
            });

            $finished = $query->chunkById(200, function ($rows) use ($columns, $deadline, &$used): bool {
                foreach ($rows as $row) {
                    foreach ($columns as $column) {
                        $text = str_replace('\\/', '/', (string) $row->{$column});

                        if (preg_match_all('~(?:blog|collections|home)/[A-Za-z0-9_.-]+\.[A-Za-z0-9]+~', $text, $matches) > 0) {
                            foreach ($matches[0] as $path) {
                                $used[$path] = true;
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
}
