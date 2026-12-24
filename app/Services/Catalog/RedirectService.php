<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\Redirect;
use Illuminate\Support\Facades\DB;

/**
 * 301 redirects for changed slugs (SF-80, D-018).
 *
 * Invariants kept by {@see record()}: no chains (every `to_path` is a live path, never another
 * `from_path`) and no loops (a path that is live again stops being a redirect source).
 * Lookups happen only on a 404 on the storefront, so ordinary requests never touch this table.
 */
final class RedirectService
{
    /**
     * Register that content moved from $oldPath to $newPath.
     *
     * @param  bool  $live  false for content visitors cannot see (a draft): its moves never remove or replace a
     *                      redirect of another address, so it cannot break the old link of a live page
     */
    public function record(string $oldPath, string $newPath, bool $live = true): void
    {
        $old = $this->normalizePath($oldPath);
        $new = $this->normalizePath($newPath);

        if ($old === $new || ! self::isSafeTarget($new) || ! self::isSafeTarget($old)) {
            return;
        }

        DB::transaction(function () use ($old, $new, $live): void {
            // The new path is live again: it must not be a redirect source (loop). Content that is not live only takes
            // back its own former address.
            Redirect::query()->where('from_path', $new)->when(! $live, fn ($query) => $query->where('to_path', $old))->delete();

            // Everything that pointed to the old path now points to the new one (no chains).
            Redirect::query()->where('to_path', $old)->update(['to_path' => $new]);

            if ($live) {
                Redirect::query()->updateOrCreate(['from_path' => $old], ['to_path' => $new]);
            } else {
                Redirect::query()->firstOrCreate(['from_path' => $old], ['to_path' => $new]);
            }
        });
    }

    /**
     * Only a site-local path may be a redirect target: a single leading slash, not followed by `/` or `\\`
     * (browsers treat `/\\host` like `//host`), and no backslash or control characters.
     */
    public static function isSafeTarget(string $path): bool
    {
        return preg_match('#^/(?![/\\\\])#', $path) === 1
            && ! str_contains($path, '\\')
            && preg_match('/[\x00-\x1f\x7f]/', $path) !== 1;
    }

    /**
     * Target path for a requested path, or null if there is no redirect.
     */
    public function find(string $path): ?string
    {
        $value = Redirect::query()->where('from_path', $this->normalizePath($path))->value('to_path');

        return is_string($value) ? $value : null;
    }

    /**
     * Drop redirects that point to a path which no longer exists (e.g. a force-deleted product).
     */
    public function forgetTarget(string $path): void
    {
        Redirect::query()->where('to_path', $this->normalizePath($path))->delete();
    }

    /**
     * Leading slash, no trailing slash, no query string.
     */
    public function normalizePath(string $path): string
    {
        $path = explode('?', $path, 2)[0];

        return '/'.trim($path, '/');
    }
}
