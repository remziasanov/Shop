<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Services\Integrations\Api\ApiOrderReader;
use App\Services\Integrations\Api\ApiResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController
{
    public function index(Request $request, ApiOrderReader $orders): JsonResponse
    {
        return ApiResponses::json($orders->page($request, $request->attributes->get('api_token')));
    }

    public function show(Request $request, ApiOrderReader $orders, string $number): JsonResponse
    {
        return ApiResponses::json($orders->one($number, $request->attributes->get('api_token')));
    }
}
