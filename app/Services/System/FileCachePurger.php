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

        $entries = array_values(array_diff($entries, ['.', '..']));

        // The first level starts at a random entry and wraps around: when one night's budget runs out, the next night
        // does not re-read the same head of the list while the tail starves.
        if ($isRoot && count($entries) > 1) {
            $offset = random_int(0, count($entries) - 1);
            $entries = array_merge(array_slice($entries, $offset), array_slice($entries, 0, $offset));
        }

        $deleted = 0;

        foreach ($entries as $entry) {
            if (microtime(true) >= $deadline) {
                return $deleted;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if (is_link($path)) {
                continue;
            }

            if (is_dir($path)) {
                $deleted += $this->walk($path, $deadline, false);
            } elseif ($this->purgeIfExpired($path)) {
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
     *
     * The expiry is read and the file is removed under an exclusive non-blocking flock, the same lock FileStore takes
     * in put(), add() and get(): a file that is being written or read is skipped. Residual race: a writer that opened
     * the file before the unlink and waits for the lock writes into the removed file, so its fresh entry is lost (a
     * counter or a lock starts over early); the purge runs once a night (shop:cleanup, 04:40), so this is accepted.
     * Where an open file cannot be unlinked (Windows dev machines) the file is simply skipped.
     */
    private function purgeIfExpired(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                return false;
            }

            $head = fread($handle, self::EXPIRY_LENGTH);

            if ($head === false || strlen($head) !== self::EXPIRY_LENGTH || ! ctype_digit($head) || time() < (int) $head) {
                return false;
            }

            return @unlink($path);
        } finally {
            fclose($handle);
        }
    }
}
