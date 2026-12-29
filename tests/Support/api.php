<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Models\ApiToken;
use App\Settings\IntegrationSettings;
use Illuminate\Testing\TestResponse;

/**
 * The API switched on.
 *
 * @param  array<string, mixed>  $values
 */
function apiOn(array $values = []): IntegrationSettings
{
    $settings = app(IntegrationSettings::class);

    foreach (array_merge(['api_enabled' => true, 'api_seen' => true], $values) as $name => $value) {
        $settings->{$name} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * A token with a known value.
 *
 * @param  list<ApiAbility>|null  $abilities  null = every ability
 * @param  array<string, mixed>  $attributes
 * @return array{0: ApiToken, 1: string}
 */
function apiToken(?array $abilities = null, array $attributes = []): array
{
    $plain = 'shp_'.str_pad((string) (ApiToken::query()->count() + 1), 40, 'a', STR_PAD_LEFT);
    $token = new ApiToken;
    $token->forceFill(array_merge([
        'name' => 'Склад',
        'token_prefix' => substr($plain, 0, 8),
        'token_hash' => hash('sha256', $plain),
        'abilities' => array_map(fn (ApiAbility $ability): string => $ability->value, $abilities ?? ApiAbility::cases()),
        'expires_at' => now()->addYear(),
    ], $attributes))->save();

    return [$token, $plain];
}

/**
 * A request with a raw body (as a client sends it) and no cookies.
 *
 * @param  array<array-key, mixed>|string|null  $body
 * @param  array<string, string>  $headers
 */
function apiCall(object $test, string $method, string $uri, ?string $token = null, array|string|null $body = null, array $headers = [], string $ip = '203.0.113.7'): TestResponse
{
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip];

    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return $test->call($method, '/api/v1/'.ltrim($uri, '/'), [], [], [], $server, is_array($body) ? (string) json_encode($body) : $body);
}
