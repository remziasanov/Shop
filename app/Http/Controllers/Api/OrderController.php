<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ExchangeOrdersFormat;
use App\Services\Integrations\Api\ApiOrderReader;
use App\Services\Integrations\Api\ApiResponses;
use App\Services\Integrations\Exchange\ExchangeOrdersApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OrderController
{
    public function index(Request $request, ApiOrderReader $orders): JsonResponse
    {
        return ApiResponses::json($orders->page($request, $request->attributes->get('api_token')));
    }

    /** IX-09: a file, not JSON; the errors keep the format of the API. */
    public function export(Request $request, ExchangeOrdersApi $orders): Response
    {
        $result = $orders->export($request, $request->attributes->get('api_token'));
        $request->attributes->set('api_items', $result['orders']);
        $commerceMl = $result['format'] === ExchangeOrdersFormat::CommerceMl;

        return new Response($result['body'], 200, [
            'Content-Type' => $commerceMl ? 'application/xml; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="orders-'.now()->format('Ymd-His').($commerceMl ? '.xml' : '.xlsx').'"',
            'X-Next-Since' => $result['next_since'],
            'X-Has-More' => $result['more'] ? '1' : '0',
        ]);
    }

    public function show(Request $request, ApiOrderReader $orders, string $number): JsonResponse
    {
        return ApiResponses::json($orders->one($number, $request->attributes->get('api_token')));
    }
}
