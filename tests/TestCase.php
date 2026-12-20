<?php

declare(strict_types=1);

namespace Tests;

use App\Services\Catalog\CatalogVersion;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The catalog version is memoized in a static: every test starts without the previous test's token.
        CatalogVersion::reset();

        // No test may reach the network: every unfaked outgoing request is blocked with a StrayRequestException. Code
        // that catches exceptions (the notification listeners' safely(), ImageFetcher) only logs it, so such a test still
        // passes: look for StrayRequestException in storage/logs. Tests that swap the HTTP factory call this again.
        Http::preventStrayRequests();
    }
}
