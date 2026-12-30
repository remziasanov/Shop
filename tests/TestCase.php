<?php

declare(strict_types=1);

namespace Tests;

use App\Services\Catalog\CatalogVersion;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\ParallelTesting;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->isolateFiles();

        // The catalog version is memoized in a static: every test starts without the previous test's token.
        CatalogVersion::reset();

        // No test may reach the network: every unfaked outgoing request is blocked with a StrayRequestException. Code
        // that catches exceptions may still let such a test pass: the notification listeners' safely() logs it (look in
        // storage/logs), ImageFetcher turns it into an import warning, StaffMessageSync drops it. Tests that swap the
        // HTTP factory call this again.
        Http::preventStrayRequests();
    }

    /**
     * Two test runs in one checkout must not share (and wipe) files under `storage/framework/testing`, so every process
     * gets its own token with its PID:
     * - `Storage::fake()` writes to `disks/<disk>_test_<token>`; the token is set after the parent's set-up, so the
     *   database, cache prefix and view path of a parallel run keep Laravel's own token;
     * - the heartbeat, price boundaries, sitemap and sitemap lock paths of phpunit.xml get the token as a suffix.
     * What the process created is removed when it ends.
     */
    private function isolateFiles(): void
    {
        static $token = null;
        static $cleanup = false;

        $token ??= ($_SERVER['TEST_TOKEN'] ?? '0').'_'.getmypid();

        ParallelTesting::resolveTokenUsing(static fn (): string => $token);

        $paths = [];

        foreach (['shop.heartbeat_path', 'shop.pricing_boundaries_path', 'shop.sitemap_dir', 'shop.sitemap_lock_path'] as $key) {
            if (is_string($path = config($key))) {
                config([$key => $paths[] = $path.'_'.$token]);
            }
        }

        if ($cleanup) {
            return;
        }

        $cleanup = true;
        $patterns = [storage_path('framework/testing/disks').'/*_test_'.$token];

        // The suffixed paths themselves and the files named after them (`heartbeat_<token>.cli.json`). Nothing may follow
        // the PID but a dot: `*_<token>*` would also match a live process whose PID starts with the same digits.
        foreach ($paths as $path) {
            array_push($patterns, $path, $path.'.*');
        }

        register_shutdown_function(static function () use ($patterns): void {
            $files = new Filesystem;

            foreach ($patterns as $pattern) {
                foreach (glob($pattern) ?: [] as $path) {
                    is_dir($path) ? $files->deleteDirectory($path) : $files->delete($path);
                }
            }
        });
    }
}
