<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Services\Integrations\Api\ApiPriceReader;
use App\Services\Integrations\Api\ApiPriceWriter;
use App\Services\Integrations\Api\ApiResponses;
use App\Services\Integrations\Api\ApiWriteBudget;
use App\Services\Integrations\Api\ApiWriteResult;
use App\Services\Integrations\Api\ApiWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PriceController
{
    public function index(Request $request, ApiPriceReader $reader): JsonResponse
    {
        return ApiResponses::json($reader->read($request));
    }

    public function update(Request $request, ApiWrites $writes, ApiPriceWriter $writer): JsonResponse
    {
        $token = $request->attributes->get('api_token');

        return $writes->run($request, $token, fn (array $rows, ApiWriteBudget $budget): ApiWriteResult => $writer->write($token, $rows, $budget));
    }
}
