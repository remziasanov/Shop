<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeFormat;
use App\Exceptions\ExchangeFileException;
use App\Models\ExchangeSource;
use App\Settings\IntegrationSettings;
use Carbon\CarbonImmutable;

/**
 * IX-04: the folder of a source. The newest file with a fitting extension is taken once its size and modification time
 * stayed the same between two looks at least a minute apart; a processed file goes to `done/` (the last five are
 * kept), together with older files of the same kind, so that a stale one is never imported after a newer one.
 */
final class ExchangeFolder
{
    public const STABLE_SECONDS = 60;

    public const KEEP_DONE = 5;

    public function __construct(private readonly ExchangePaths $paths) {}

    /**
     * The newest suitable file, or null.
     */
    public function newest(ExchangeSource $source): ?string
    {
        $directory = $this->paths->ensure($this->paths->folder($source));
        $newest = null;
        $time = -1;

        foreach ($this->files($source, $directory) as $name) {
            clearstatcache(true, $directory.'/'.$name);
            $mtime = (int) filemtime($directory.'/'.$name);

            if ($mtime > $time || ($mtime === $time && strcmp($name, (string) $newest) > 0)) {
                [$newest, $time] = [$name, $mtime];
            }
        }

        return $newest;
    }

    /**
     * Whether the newest file is ready. The first look at a file only remembers its size and time (in the options of
     * the source).
     *
     * @return array{name: string|null, ready: bool, observed: bool} observed: something new was remembered
     */
    public function observe(ExchangeSource $source): array
    {
        $name = $this->newest($source);
        $options = $source->options ?? [];
        $seen = is_array($options['pending_file'] ?? null) ? $options['pending_file'] : null;

        if ($name === null) {
            $this->forget($source);

            return ['name' => null, 'ready' => false, 'observed' => false];
        }

        $path = $this->paths->folder($source).'/'.$name;
        clearstatcache(true, $path);
        $size = (int) filesize($path);
        $mtime = (int) filemtime($path);

        if ($seen === null || $seen['name'] !== $name || $seen['size'] !== $size || $seen['mtime'] !== $mtime) {
            $options['pending_file'] = ['name' => $name, 'size' => $size, 'mtime' => $mtime, 'seen_at' => now()->getTimestamp()];
            $source->forceFill(['options' => $options])->save();

            return ['name' => $name, 'ready' => false, 'observed' => true];
        }

        return ['name' => $name, 'ready' => now()->getTimestamp() - (int) $seen['seen_at'] >= self::STABLE_SECONDS, 'observed' => false];
    }

    /**
     * A temporary copy of a file of the folder.
     *
     * @throws ExchangeFileException
     */
    public function copy(ExchangeSource $source, string $name): ExchangeFile
    {
        $path = $this->pathOf($source, $name);
        clearstatcache(true, $path);
        $bytes = (int) filesize($path);

        if ($bytes > app(IntegrationSettings::class)->exchange_max_mb * 1024 * 1024) {
            throw new ExchangeFileException('too_big');
        }

        if ($bytes === 0) {
            throw new ExchangeFileException('empty');
        }

        $time = CarbonImmutable::createFromTimestamp((int) filemtime($path), config('app.timezone'));
        $copy = $this->paths->temporary();

        if (! @copy($path, $copy)) {
            throw new ExchangeFileException('folder');
        }

        return new ExchangeFile($copy, $bytes, $time, folderName: $name, sha256: (string) hash_file('sha256', $copy));
    }

    /**
     * Move the processed file and every older one of its kind to `done/`. A file that was written again since it was
     * copied stays where it is, unread as it is, for the next look.
     */
    public function done(ExchangeSource $source, ExchangeFile $processed): void
    {
        $name = (string) $processed->folderName;
        $directory = $this->paths->folder($source);
        $done = $this->paths->ensure($directory.'/'.ExchangePaths::DONE);
        $limit = $processed->time->getTimestamp();

        foreach ($this->files($source, $directory) as $file) {
            $path = $directory.'/'.$file;
            clearstatcache(true, $path);

            if ($file === $name ? $this->changed($path, $processed) : (int) filemtime($path) > $limit) {
                continue;
            }

            @rename($path, $done.'/'.now()->format('Ymd-His').'-'.$file);
        }

        $this->forget($source);
        $this->prune($source);
    }

    private function changed(string $path, ExchangeFile $processed): bool
    {
        return (int) filesize($path) !== $processed->bytes
            || (int) filemtime($path) !== $processed->time->getTimestamp()
            || hash_file('sha256', $path) !== $processed->sha256;
    }

    public function prune(ExchangeSource $source): int
    {
        $done = $this->paths->folder($source).'/'.ExchangePaths::DONE;

        if (! is_dir($done)) {
            return 0;
        }

        $files = array_values(array_filter(scandir($done) ?: [], fn (string $name): bool => is_file($done.'/'.$name)));
        rsort($files, SORT_STRING);
        $removed = 0;

        foreach (array_slice($files, self::KEEP_DONE) as $name) {
            $removed += @unlink($done.'/'.$name) ? 1 : 0;
        }

        return $removed;
    }

    public function forget(ExchangeSource $source): void
    {
        $options = $source->options ?? [];

        if (array_key_exists('pending_file', $options)) {
            unset($options['pending_file']);
            $source->forceFill(['options' => $options])->save();
        }
    }

    /**
     * @return list<string> plain files of the folder with a fitting extension: no dot files, no links
     */
    private function files(ExchangeSource $source, string $directory): array
    {
        $extensions = match ($source->format) {
            ExchangeFormat::Xlsx => ['xlsx'],
            ExchangeFormat::Csv => ['csv', 'txt'],
            ExchangeFormat::CommerceMl => ['xml'],
        };
        $files = [];

        foreach (scandir($directory) ?: [] as $name) {
            $path = $directory.'/'.$name;

            if (! str_starts_with($name, '.') && ! is_link($path) && is_file($path)
                && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $extensions, true)) {
                $files[] = $name;
            }
        }

        return $files;
    }

    /**
     * @throws ExchangeFileException
     */
    private function pathOf(ExchangeSource $source, string $name): string
    {
        $directory = $this->paths->folder($source);
        $real = realpath($directory.'/'.$name);
        $base = realpath($directory);

        if ($real === false || $base === false || dirname($real) !== $base || is_link($directory.'/'.$name)) {
            throw new ExchangeFileException('folder');
        }

        return $real;
    }
}
