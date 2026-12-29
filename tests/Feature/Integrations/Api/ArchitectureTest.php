<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Http\Middleware\AuthenticateApiToken;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

/** @return array<string, string> file => code without comments */
function apiSources(string $directory): array
{
    $sources = [];

    foreach (File::allFiles(base_path($directory)) as $file) {
        $code = '';

        foreach (token_get_all($file->getContents()) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        $sources[$file->getRelativePathname()] = $code;
    }

    return $sources;
}

it('registers exactly the addresses of version 1, each with the token check and an ability (API-05)', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => $route->uri() === 'api' || str_starts_with($route->uri(), 'api/'))
        ->mapWithKeys(function (RoutingRoute $route): array {
            $checks = array_values(array_filter($route->gatherMiddleware(), fn (string $m): bool => str_starts_with($m, AuthenticateApiToken::class.':')));
            expect($checks)->toHaveCount(1, $route->uri());

            return [implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri() => substr($checks[0], strlen(AuthenticateApiToken::class) + 1)];
        })->all();

    expect($routes)->toBe([
        'GET api/v1/ping' => 'any',
        'GET api/v1/orders' => ApiAbility::OrdersRead->value,
        'GET api/v1/orders/export' => ApiAbility::OrdersRead->value,
        'GET api/v1/orders/{number}' => ApiAbility::OrdersRead->value,
        'GET api/v1/stock' => ApiAbility::StockRead->value,
        'PUT api/v1/stock' => ApiAbility::StockWrite->value,
        'GET api/v1/prices' => ApiAbility::PricesRead->value,
        'PUT api/v1/prices' => ApiAbility::PricesWrite->value,
    ]);
});

it('keeps the API controllers without database writes (API-09)', function (): void {
    foreach (apiSources('app/Http/Controllers/Api') as $file => $code) {
        expect($code)->not->toMatch('/DB::|->(update|save|create|insert|delete|forceFill|fill)\(|::(create|insert|update)\(|\b(Product|ProductVariant|ProductPriceTier|PriceListItem)\b/', $file);
    }
});

it('uses no floating point in the API services (NF-180)', function (): void {
    foreach (apiSources('app/Services/Integrations/Api') as $file => $code) {
        expect($code)->not->toMatch('/\bfloat\b|\(float\)|floatval/', $file);
    }
});

it('changes stock only through StockService (API-07)', function (): void {
    foreach (apiSources('app/Services/Integrations/Api') as $file => $code) {
        expect($code)->not->toMatch('/->(stock_qty|reserved_qty)\s*=[^=]|DB::table/', $file);
    }
});
