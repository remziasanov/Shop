<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PingController;
use App\Http\Controllers\Api\PriceController;
use App\Http\Controllers\Api\StockController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Services\Integrations\Api\ApiAuthenticator;
use Illuminate\Support\Facades\Route;

// API-05, D-400: version 1 has exactly these addresses (prefix api/v1, outside the web group). The list is closed: an
// architecture test checks it, and every route carries the token check with its ability.
$token = fn (ApiAbility|string $ability): string => AuthenticateApiToken::class.':'.($ability instanceof ApiAbility ? $ability->value : $ability);

Route::get('ping', PingController::class)->middleware($token(ApiAuthenticator::ANY))->name('api.ping');
Route::get('orders', [OrderController::class, 'index'])->middleware($token(ApiAbility::OrdersRead))->name('api.orders.index');
// IX-09: the exchange file; before `orders/{number}`.
Route::get('orders/export', [OrderController::class, 'export'])->middleware($token(ApiAbility::OrdersRead))->name('api.orders.export');
Route::get('orders/{number}', [OrderController::class, 'show'])->middleware($token(ApiAbility::OrdersRead))->name('api.orders.show');
Route::get('stock', [StockController::class, 'index'])->middleware($token(ApiAbility::StockRead))->name('api.stock.index');
Route::put('stock', [StockController::class, 'update'])->middleware($token(ApiAbility::StockWrite))->name('api.stock.update');
Route::get('prices', [PriceController::class, 'index'])->middleware($token(ApiAbility::PricesRead))->name('api.prices.index');
Route::put('prices', [PriceController::class, 'update'])->middleware($token(ApiAbility::PricesWrite))->name('api.prices.update');
