<?php

declare(strict_types=1);

namespace App\Services\Delivery\Hints;

use App\Enums\DeliveryFailureKind;
use App\Exceptions\CarrierFailure;
use App\Services\Delivery\Carriers\CarrierClient;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * AH-02: the one request to the address hint service, hardened like {@see CarrierClient}: a fixed address, no redirects,
 * no retries, 2 s / 3 s, a size cap; the key goes into the header only and is in no message.
 *
 * Verify with the documentation of the service before relying on it: the address, the `Authorization: Token` header and
 * the body and answer fields.
 */
final class DadataClient
{
    public const URL = 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/suggest/address';

    public const CONNECT_SECONDS = 2;

    public const TIMEOUT_SECONDS = 3;

    /**
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>> the `suggestions` of the answer
     *
     * @throws CarrierFailure
     */
    public function suggest(string $key, array $body): array
    {
        $oversized = false;

        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'progress' => CarrierClient::sizeGuard(function () use (&$oversized): void {
                    $oversized = true;
                }),
            ])->connectTimeout(self::CONNECT_SECONDS)->timeout(self::TIMEOUT_SECONDS)
                ->withHeaders(['Authorization' => 'Token '.$key, 'Accept' => 'application/json'])
                ->asJson()->post(self::URL, $body);
        } catch (Throwable $e) {
            $response = $e;
        }

        $failure = CarrierClient::failureOf($response, $oversized);

        if ($failure !== null) {
            // Without the text: it may hold the request.
            throw new CarrierFailure($failure->kind, '', $failure->httpStatus);
        }

        /** @var Response $response */
        $rows = $response->successful() ? $response->json('suggestions') : null;

        if (! is_array($rows)) {
            throw new CarrierFailure(DeliveryFailureKind::Parse, '', $response->status());
        }

        return array_values(array_filter($rows, is_array(...)));
    }
}
