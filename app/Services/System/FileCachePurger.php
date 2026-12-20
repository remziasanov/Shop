<?php

declare(strict_types=1);

namespace App\Services\System;

/**
 * Garbage collector of the file cache (`CACHE_STORE=file`, TZ section 2).
 *
 * Laravel's FileStore removes an expired entry only when the same key is read again; per-client throttle keys, lock
 * entries and version-keyed caches are never read again and would pile up between deploys. Each cache file starts with
 * the expiry Unix timestamp (10 digits, 9999999999 = forever) followed by the serialized payload, so the purge reads
 * only those 10 bytes. Directories are walked one level at a time (no list of all paths in memory) and the walk stops
 * at the deadline, so a huge cache is cleaned over several nightly runs.
 */
final class FileCachePurger
{
    private const EXPIRY_LENGTH = 10;

    /**
     * Deletes expired cache files of the file store (and of its lock directory) and removes the emptied sub-directories.
     *
     * @return int number of deleted cache files
     */
    public function purge(float $deadline): int
    {
        $deleted = 0;

        foreach ($this->roots() as $root) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $deleted += $this->walk($root, $deadline, true);
        }

        return $deleted;
    }

    /**
     * @return list<string>
     */
    private function roots(): array
    {
        $roots = [];

        foreach (['path', 'lock_path'] as $key) {
            $path = config('cache.stores.file.'.$key);

            if (is_string($path) && $path !== '' && is_dir($path)) {
                $roots[realpath($path) ?: $path] = $path;
            }
        }

        return array_values($roots);
    }

    private function walk(string $directory, float $deadline, bool $isRoot): int
    {
        $entries = @scandir($directory);

        if ($entries === false) {
            return 0;
        }

        $deleted = 0;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            if (microtime(true) >= $deadline) {
                return $deleted;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if (is_link($path)) {
                continue;
            }

            if (is_dir($path)) {
                $deleted += $this->walk($path, $deadline, false);
            } elseif ($this->isExpired($path) && @unlink($path)) {
                $deleted++;
            }
        }

        // A hash sub-directory with nothing left in it; rmdir fails (and is ignored) when a writer was faster.
        if (! $isRoot && @scandir($directory) === ['.', '..']) {
            @rmdir($directory);
        }

        return $deleted;
    }

    /**
     * The file starts with 10 digits in the past. Anything else (a partial write, `.gitignore`) is left alone.
     * A writer that re-creates the same expired key between this read and the unlink loses its fresh entry (a counter
     * or a lock starts over early); the purge runs once a night (shop:cleanup, 04:40), so the window is accepted.
     */
    private function isExpired(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $head = fread($handle, self::EXPIRY_LENGTH);
        fclose($handle);

        if ($head === false || strlen($head) !== self::EXPIRY_LENGTH || ! ctype_digit($head)) {
            return false;
        }

        return time() >= (int) $head;
    }
}
