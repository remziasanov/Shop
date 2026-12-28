<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\ApiJournalMode;
use App\Enums\SignInIpMode;
use App\Models\ApiRequest;
use App\Models\ApiToken;
use App\Services\Integrations\Api\ApiOrderReader;
use App\Settings\IntegrationSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** @return list<string> */
function apiQueries(Closure $work): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $work();
    DB::getEventDispatcher()->forget(QueryExecuted::class);

    return $queries;
}

it('answers every api address like an unknown one while the API is off, with no query (API-01)', function (): void {
    config(['app.debug' => false]);
    [, $plain] = apiToken();
    $reference = apiCall($this, 'GET', 'no-such-route')->assertNotFound()->getContent();
    $expected = str_replace('no-such-route', '{p}', (string) $reference);

    $calls = [['GET', 'ping'], ['GET', 'orders'], ['PUT', 'stock'], ['DELETE', 'stock'], ['POST', 'ping'], ['OPTIONS', 'prices']];

    foreach ($calls as [$method, $path]) {
        foreach ([null, $plain, 'shp_'.str_repeat('z', 40)] as $token) {
            $responses = [];
            $queries = apiQueries(function () use ($method, $path, $token, &$responses): void {
                $responses[] = apiCall($this, $method, $path, $token);
            });

            expect($queries)->toBe([])
                ->and($responses[0]->getStatusCode())->toBe(404, $method.' '.$path)
                ->and(str_replace($path, '{p}', (string) $responses[0]->getContent()))->toBe($expected);
        }
    }

    expect(ApiRequest::query()->count())->toBe(0);
});

it('answers in the API format, never cached, without sessions, cookies or CORS (API-01, API-11)', function (): void {
    apiOn();
    [, $plain] = apiToken();

    $response = apiCall($this, 'GET', 'ping', $plain, null, ['Origin' => 'https://evil.example'])->assertOk()
        ->assertJsonStructure(['shop', 'time', 'abilities']);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and(auth()->guest())->toBeTrue();

    apiCall($this, 'GET', 'no-such-route', $plain)->assertNotFound()->assertExactJson(['error' => ['code' => 'not_found', 'message' => __('api.errors.not_found')]]);
    $response = apiCall($this, 'DELETE', 'stock', $plain)->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('refuses a token in the address before anything and journals it without the value (API-03)', function (): void {
    apiOn();
    [, $plain] = apiToken();

    foreach (['token', 'api_key'] as $name) {
        apiCall($this, 'GET', 'ping?'.$name.'='.$plain, $plain)->assertStatus(400)->assertJsonPath('error.code', 'token_in_url');
    }

    $lines = ApiRequest::query()->get();
    expect($lines)->toHaveCount(2)
        ->and($lines[0]->status)->toBe(400)
        ->and($lines[0]->api_token_id)->toBeNull()
        ->and(json_encode($lines->toArray()))->not->toContain($plain);
});

it('gives one and the same 401 for every bad token (API-03)', function (): void {
    apiOn();
    [, $good] = apiToken();
    [, $revoked] = apiToken(null, ['revoked_at' => now()]);
    [, $expired] = apiToken(null, ['expires_at' => now()->subSecond()]);
    [, $foreign] = apiToken(null, ['allowed_ips' => ['198.51.100.0/24', '2001:db8::/32']]);

    $bodies = [];

    foreach ([null, 'shp_'.str_repeat('q', 40), 'not-a-token', $revoked, $expired, $foreign] as $i => $token) {
        // An address per case, so the failures do not add up to the block.
        $response = apiCall($this, 'GET', 'ping', $token, null, [], '192.0.2.'.($i + 1))->assertStatus(401);
        $bodies[] = $response->getContent();
    }

    apiCall($this, 'GET', 'ping', null, null, ['Authorization' => 'Basic '.base64_encode('a:b')], '192.0.2.50')->assertStatus(401);

    expect(array_unique($bodies))->toHaveCount(1);
    apiCall($this, 'GET', 'ping', $good)->assertOk();
});

it('accepts the allowed addresses of a token, IPv4 and IPv6, with ranges (API-03)', function (): void {
    apiOn();
    [, $plain] = apiToken(null, ['allowed_ips' => ['198.51.100.7', '203.0.113.0/28', '2001:db8::/32']]);

    foreach (['198.51.100.7', '203.0.113.15', '2001:db8:1::5', '::ffff:198.51.100.7'] as $ip) {
        apiCall($this, 'GET', 'ping', $plain, null, [], $ip)->assertOk();
    }

    foreach (['198.51.100.8', '203.0.113.16', '2001:db9::1'] as $ip) {
        apiCall($this, 'GET', 'ping', $plain, null, [], $ip)->assertStatus(401);
    }
});

it('requires the ability of the route (API-04, API-05)', function (string $method, string $path, ApiAbility $ability): void {
    apiOn();
    [, $without] = apiToken(array_values(array_filter(ApiAbility::cases(), fn (ApiAbility $a): bool => $a !== $ability)));
    [, $only] = apiToken([$ability]);

    apiCall($this, $method, $path, $without, $method === 'PUT' ? ['items' => [['sku' => 'X', 'stock' => 1, 'price' => '1']]] : null)
        ->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    expect(apiCall($this, $method, $path, $only, $method === 'PUT' ? ['items' => [['sku' => 'X', 'stock' => 1, 'price' => '1']]] : null)->getStatusCode())
        ->not->toBeIn([401, 403]);
})->with([
    ['GET', 'orders', ApiAbility::OrdersRead],
    ['GET', 'orders/Z-1', ApiAbility::OrdersRead],
    ['GET', 'stock', ApiAbility::StockRead],
    ['PUT', 'stock', ApiAbility::StockWrite],
    ['GET', 'prices', ApiAbility::PricesRead],
    ['PUT', 'prices', ApiAbility::PricesWrite],
]);

it('limits reads per minute and writes at half of it, with headers and Retry-After (API-10)', function (): void {
    apiOn(['api_rate_per_minute' => 4]);
    [, $plain] = apiToken();

    foreach ([3, 2, 1, 0] as $remaining) {
        apiCall($this, 'GET', 'ping', $plain)->assertOk()->assertHeader('X-RateLimit-Limit', '4')->assertHeader('X-RateLimit-Remaining', (string) $remaining);
    }

    $response = apiCall($this, 'GET', 'ping', $plain)->assertStatus(429)->assertJsonPath('error.code', 'rate_limited')->assertHeader('X-RateLimit-Remaining', '0');
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);

    foreach ([1, 0] as $remaining) {
        apiCall($this, 'PUT', 'stock', $plain, ['items' => [['sku' => 'X', 'stock' => 1]]])->assertOk()->assertHeader('X-RateLimit-Limit', '2')->assertHeader('X-RateLimit-Remaining', (string) $remaining);
    }

    apiCall($this, 'PUT', 'stock', $plain, ['items' => [['sku' => 'X', 'stock' => 1]]])->assertStatus(429);
});

it('blocks an address after 10 failed checks for 5 minutes without a query (API-03)', function (): void {
    apiOn();
    [, $plain] = apiToken();
    $this->travelTo('2027-02-01 10:00:00');

    foreach (range(1, 10) as $attempt) {
        apiCall($this, 'GET', 'ping', 'shp_'.str_repeat('x', 40))->assertStatus(401);
    }

    app(IntegrationSettings::class)->api_enabled;
    $responses = [];
    $queries = apiQueries(function () use ($plain, &$responses): void {
        $responses[] = apiCall($this, 'GET', 'ping', $plain);
        $responses[] = apiCall($this, 'GET', 'ping', 'shp_'.str_repeat('x', 40));
    });

    expect($queries)->toBe([])
        ->and($responses[0]->getStatusCode())->toBe(429)
        ->and($responses[1]->getStatusCode())->toBe(429)
        ->and((int) $responses[0]->headers->get('Retry-After'))->toBeGreaterThan(290);

    // Another address is not blocked.
    apiCall($this, 'GET', 'ping', $plain, null, [], '192.0.2.9')->assertOk();

    $this->travelTo('2027-02-01 10:05:01');
    apiCall($this, 'GET', 'ping', $plain)->assertOk();
});

it('checks a token with one query and moves last_used_at at most once a minute (NF-176, API-03)', function (): void {
    apiOn();
    $this->travelTo('2027-02-01 10:00:00');
    [$token, $plain] = apiToken(null, ['last_used_at' => now()]);
    apiCall($this, 'GET', 'ping', $plain)->assertOk();

    $queries = apiQueries(fn () => apiCall($this, 'GET', 'ping', $plain)->assertOk());
    expect(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'api_tokens'))))->toHaveCount(1)
        ->and($queries)->toHaveCount(1);

    $this->travelTo('2027-02-01 10:00:59');
    apiCall($this, 'GET', 'ping', $plain)->assertOk();
    expect(ApiToken::query()->find($token->id)->last_used_at->toDateTimeString())->toBe('2027-02-01 10:00:00');

    $this->travelTo('2027-02-01 10:01:30');
    apiCall($this, 'GET', 'ping', $plain)->assertOk();
    expect(ApiToken::query()->find($token->id)->last_used_at->toDateTimeString())->toBe('2027-02-01 10:01:30');
});

it('limits the body to 256 KB (API-07)', function (): void {
    apiOn();
    [, $plain] = apiToken();

    apiCall($this, 'PUT', 'stock', $plain, '{"items":[{"sku":"'.str_repeat('a', 262144).'","stock":1}]}')
        ->assertStatus(413)->assertJsonPath('error.code', 'payload_too_large');
});

it('shows no trace, class, SQL or path with debug on (API-11)', function (): void {
    apiOn();
    config(['app.debug' => true]);
    [, $plain] = apiToken();
    app()->bind(ApiOrderReader::class, fn () => throw new RuntimeException('SELECT secret FROM '.base_path()));

    $content = apiCall($this, 'GET', 'orders', $plain)->assertStatus(500)->assertExactJson(['error' => ['code' => 'server_error', 'message' => __('api.errors.server_error')]])->getContent();

    expect($content)->not->toContain('RuntimeException')->not->toContain('SELECT');
});

it('journals writes and errors by default, everything on demand, with the address as configured (API-12)', function (): void {
    apiOn();
    [$token, $plain] = apiToken();

    apiCall($this, 'GET', 'ping', $plain)->assertOk();
    apiCall($this, 'GET', 'stock', $plain)->assertOk();
    expect(ApiRequest::query()->count())->toBe(0);

    apiCall($this, 'PUT', 'stock', $plain, ['items' => [['sku' => 'NONE', 'stock' => 1]]])->assertOk();
    $line = ApiRequest::query()->sole();
    expect([$line->api_token_id, $line->method, $line->route, $line->status, $line->items, $line->changed, $line->ip])
        ->toBe([$token->id, 'PUT', 'api.stock.update', 200, 1, 0, '203.0.113.7']);

    apiOn(['api_journal' => ApiJournalMode::All, 'api_ip_mode' => SignInIpMode::Masked]);
    apiCall($this, 'GET', 'ping', $plain)->assertOk();
    expect(ApiRequest::query()->orderByDesc('id')->first()->route)->toBe('api.ping')
        ->and(ApiRequest::query()->orderByDesc('id')->first()->ip)->not->toBe('203.0.113.7')->toStartWith('203.0.113.');

    apiOn(['api_ip_mode' => SignInIpMode::None]);
    apiCall($this, 'GET', 'ping', $plain)->assertOk();
    expect(ApiRequest::query()->orderByDesc('id')->first()->ip)->toBeNull();
});

it('keeps the token out of the logs and the answers (API-02)', function (): void {
    apiOn(['api_journal' => ApiJournalMode::All]);
    [, $plain] = apiToken();
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });

    $bodies = [
        apiCall($this, 'GET', 'ping', $plain)->getContent(),
        apiCall($this, 'GET', 'ping?token='.$plain, $plain)->getContent(),
        apiCall($this, 'PUT', 'stock', $plain, '{oops')->getContent(),
    ];

    expect(implode('', $bodies).implode('', $logged).json_encode(DB::table('api_requests')->get()).json_encode(DB::table('api_tokens')->get()))->not->toContain($plain);
});
