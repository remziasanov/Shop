<?php

declare(strict_types=1);

use App\Services\System\Cleanup;
use App\Services\System\FileCachePurger;

/**
 * Writes a cache file the way FileStore does: the expiry timestamp followed by the payload.
 */
function cacheFile(string $root, string $name, string $content): string
{
    $directory = $root.'/'.substr($name, 0, 2).'/'.substr($name, 2, 2);
    is_dir($directory) || mkdir($directory, 0777, true);
    file_put_contents($directory.'/'.$name, $content);

    return $directory.'/'.$name;
}

beforeEach(function (): void {
    $this->cacheRoot = sys_get_temp_dir().'/shop-cache-'.bin2hex(random_bytes(4));
    mkdir($this->cacheRoot, 0777, true);
    file_put_contents($this->cacheRoot.'/.gitignore', "*\n!.gitignore\n");
    config(['cache.stores.file.path' => $this->cacheRoot, 'cache.stores.file.lock_path' => $this->cacheRoot.'/locks']);
});

afterEach(function (): void {
    exec('rm -rf '.escapeshellarg($this->cacheRoot));
});

it('removes expired cache files, keeps live and forever ones and leaves foreign files alone', function (): void {
    $expired = cacheFile($this->cacheRoot, 'aabbexpired', (time() - 100).'s:1:"x";');
    $live = cacheFile($this->cacheRoot, 'ccddlive', (time() + 3600).'s:1:"x";');
    $forever = cacheFile($this->cacheRoot, 'eeffforever', '9999999999s:1:"x";');
    $garbage = cacheFile($this->cacheRoot, 'gghhgarbage', 'not a cache file');
    $partial = cacheFile($this->cacheRoot, 'iijjpartial', '123');
    $lastDirectoryOfExpired = dirname($expired);

    expect(app(FileCachePurger::class)->purge(microtime(true) + 30))->toBe(1)
        ->and(file_exists($expired))->toBeFalse()
        ->and(is_dir($lastDirectoryOfExpired))->toBeFalse()
        ->and(is_dir(dirname($lastDirectoryOfExpired)))->toBeFalse()
        ->and(file_exists($live))->toBeTrue()
        ->and(file_exists($forever))->toBeTrue()
        ->and(file_exists($garbage))->toBeTrue()
        ->and(file_exists($partial))->toBeTrue()
        ->and(file_exists($this->cacheRoot.'/.gitignore'))->toBeTrue()
        ->and(is_dir($this->cacheRoot))->toBeTrue();
});

it('also cleans the lock directory and stops at the deadline', function (): void {
    $lock = cacheFile($this->cacheRoot.'/locks', 'kkllock', (time() - 5).'O:1:"x"');
    $expired = cacheFile($this->cacheRoot, 'mmnnexpired', (time() - 5).'s:1:"x";');

    expect(app(FileCachePurger::class)->purge(microtime(true) - 1))->toBe(0)
        ->and(file_exists($expired))->toBeTrue();

    expect(app(FileCachePurger::class)->purge(microtime(true) + 30))->toBe(2)
        ->and(file_exists($lock))->toBeFalse();
});

it('does nothing when the cache directory does not exist', function (): void {
    config(['cache.stores.file.path' => $this->cacheRoot.'/missing', 'cache.stores.file.lock_path' => $this->cacheRoot.'/missing-locks']);

    expect(app(FileCachePurger::class)->purge(microtime(true) + 30))->toBe(0);
});

it('is a step of shop:cleanup and is reported in its output', function (): void {
    cacheFile($this->cacheRoot, 'ooppexpired', (time() - 5).'s:1:"x";');

    expect(app(Cleanup::class)->run(microtime(true) + 30)['file_cache'])->toBe(1);

    cacheFile($this->cacheRoot, 'qqrrexpired', (time() - 5).'s:1:"x";');

    $this->artisan('shop:cleanup')->expectsOutput(__('cleanup.file_cache', ['count' => 1]))->assertSuccessful();
});

it('skips a file that another handle holds locked', function (): void {
    $busy = cacheFile($this->cacheRoot, 'ssttbusy', (time() - 5).'s:1:"x";');
    $free = cacheFile($this->cacheRoot, 'uuvvfree', (time() - 5).'s:1:"x";');
    $writer = fopen($busy, 'cb');
    flock($writer, LOCK_EX);

    expect(app(FileCachePurger::class)->purge(microtime(true) + 30))->toBe(1)
        ->and(file_exists($busy))->toBeTrue()
        ->and(file_exists($free))->toBeFalse();

    flock($writer, LOCK_UN);
    fclose($writer);

    expect(app(FileCachePurger::class)->purge(microtime(true) + 30))->toBe(1)
        ->and(file_exists($busy))->toBeFalse();
});
