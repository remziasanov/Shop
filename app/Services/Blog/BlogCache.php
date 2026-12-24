<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Services\Catalog\CatalogVersion;
use App\Services\Themes\ActiveTheme;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cache of the blog fragments (BL-11, BL-12) and the one version bump per operation. The keys carry the catalog
 * version and the theme; the values are plain arrays and strings (`cache.serializable_classes` is off).
 */
final class BlogCache
{
    public const TTL = 600;

    private static int $depth = 0;

    private static bool $dirty = false;

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public function remember(string $key, Closure $build, int $ttl = self::TTL): mixed
    {
        $theme = app(ActiveTheme::class);

        // TH-30: a staff theme preview is rendered fresh and never stored.
        if ($theme->isPreview()) {
            return $build();
        }

        $key = $key.':'.CatalogVersion::current().':'.$theme->cacheKey();
        $value = Cache::get($key);

        if ($value === null) {
            $value = $build();

            // «Nothing there» is not stored: unknown addresses must not fill the file cache.
            if ($value !== null) {
                Cache::put($key, $value, $ttl);
            }
        }

        return $value;
    }

    /**
     * Something visitors can see has changed: move the catalog version once the change is committed. Inside
     * {@see batch()} the bumps of all records become one.
     */
    public function changed(): void
    {
        if (self::$depth > 0) {
            self::$dirty = true;

            return;
        }

        DB::afterCommit(static fn () => CatalogVersion::bump());
    }

    /**
     * Run a bulk operation in one transaction with at most one version bump.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function batch(Closure $operation): mixed
    {
        $outermost = self::$depth === 0;
        self::$depth++;

        try {
            $result = DB::transaction($operation);
        } finally {
            self::$depth--;
            $dirty = self::$dirty;

            if ($outermost) {
                self::$dirty = false;
            }
        }

        if ($outermost && $dirty) {
            $this->changed();
        }

        return $result;
    }
}
