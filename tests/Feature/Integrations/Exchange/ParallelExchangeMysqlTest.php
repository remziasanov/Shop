<?php

declare(strict_types=1);

use App\Models\Import;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../../Support/exchange.php';

/*
 * IX-06, NF-180: two automatic runs of one source in two processes on MySQL. The second one starts while the first is
 * still waiting for the file; it must not request the file, and one import comes of it. The lock of the source lives in
 * the cache, so both processes share a file cache directory, as the web server and cron do in production.
 */

beforeEach(function (): void {
    $this->committedFixtures = false;
    $this->cacheDir = storage_path('framework/testing/exchange-parallel-'.getmypid());
    File::ensureDirectoryExists($this->cacheDir);
    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->cacheDir, 'cache.stores.file.lock_path' => $this->cacheDir]);
    Cache::forgetDriver('file');
});

afterEach(function (): void {
    File::deleteDirectory($this->cacheDir);
    cleanExchangeFolders();

    if (DB::getDriverName() === 'mysql' && $this->committedFixtures) {
        Artisan::call('migrate:fresh');
    }
});

it('requests the file once when two runs of one source overlap (IX-06, NF-180)', function (): void {
    exchangeOn();
    $source = csvSource();
    exchangeProduct('A-1', 10, '100.00');

    DB::commit();
    $this->committedFixtures = true;

    $other = null;
    Http::fake(function () use ($source, &$other) {
        // The second run, while the first one holds the source.
        $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'exchange-check', (string) $source->id], base_path(), ['SECURITY_CACHE_DIR' => $this->cacheDir]);
        $child->setTimeout(60);
        $child->run();
        $other = $child->getOutput();

        return Http::response(csvBody([['A-1', 7, '100.00']]), 200);
    });

    exchangeCheck($source);

    expect($other)->toBe('OK')
        ->and(Import::query()->count())->toBe(1);
    Http::assertSentCount(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'two processes need one database: MySQL');
