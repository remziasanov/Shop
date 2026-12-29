<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\ApiToken;
use App\Settings\GeneralSettings;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PingController
{
    public function __invoke(Request $request, GeneralSettings $settings): JsonResponse
    {
        /** @var ApiToken $token */
        $token = $request->attributes->get('api_token');

        return new JsonResponse(['shop' => $settings->shop_name, 'time' => now()->format(DateTimeInterface::ATOM), 'abilities' => $token->abilities], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
