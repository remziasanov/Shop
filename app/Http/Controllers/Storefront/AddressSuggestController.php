<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\HintKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\AddressSuggestRequest;
use App\Services\Delivery\Hints\AddressHints;
use Illuminate\Http\JsonResponse;

/** AH-02: POST /address/suggest. */
final class AddressSuggestController extends Controller
{
    public function __invoke(AddressSuggestRequest $request, AddressHints $hints): JsonResponse
    {
        /** @var array{kind: string, q: string, region?: string|null, city?: string|null} $data */
        $data = $request->validated();

        return response()->json(['suggestions' => $hints->suggest(HintKind::from($data['kind']), $data['q'], $data['region'] ?? null, $data['city'] ?? null)])
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'private, no-store');
    }
}
