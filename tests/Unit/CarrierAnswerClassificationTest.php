<?php

declare(strict_types=1);

use App\Enums\DeliveryFailureKind;
use App\Services\Delivery\Carriers\CarrierClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/*
 * DL-03, NF-128: what an answer of a delivery service counts as. `Http::fake()` bypasses cURL, so the size guard and the
 * classification are checked directly.
 */

it('notes and stops an answer over 8 MB', function (int $total, int $received): void {
    $noted = 0;
    $guard = CarrierClient::sizeGuard(function () use (&$noted): void {
        $noted++;
    });

    expect(fn () => $guard($total, $received))->toThrow(RuntimeException::class)->and($noted)->toBe(1);
})->with([
    'announced' => [CarrierClient::MAX_BYTES + 1, 0],
    'received' => [0, CarrierClient::MAX_BYTES + 1],
]);

it('lets an answer of the limit through', function (): void {
    $noted = 0;
    CarrierClient::sizeGuard(function () use (&$noted): void {
        $noted++;
    })(CarrierClient::MAX_BYTES, CarrierClient::MAX_BYTES);

    expect($noted)->toBe(0);
});

it('classifies a cut answer that came as 200 as a size failure', function (): void {
    $ok = new Response(new PsrResponse(200, [], '{"tariffs":'));
    $large = new Response(new PsrResponse(200, ['Content-Length' => (string) (CarrierClient::MAX_BYTES + 1)], ''));

    expect(CarrierClient::failureOf($ok, true)?->kind)->toBe(DeliveryFailureKind::Size)
        ->and(CarrierClient::failureOf($large, false)?->kind)->toBe(DeliveryFailureKind::Size)
        ->and(CarrierClient::failureOf($ok, false))->toBeNull();
});

it('classifies the other failures', function (mixed $answer, DeliveryFailureKind $kind): void {
    expect(CarrierClient::failureOf($answer, false)?->kind)->toBe($kind);
})->with([
    'time-out' => [new ConnectionException('cURL error 28: Operation timed out'), DeliveryFailureKind::Timeout],
    'network' => [new ConnectionException('cURL error 7'), DeliveryFailureKind::Network],
    '5xx' => [new Response(new PsrResponse(502)), DeliveryFailureKind::ServerError],
    '401' => [new Response(new PsrResponse(401)), DeliveryFailureKind::Auth],
    '429' => [new Response(new PsrResponse(429)), DeliveryFailureKind::Limit],
    'redirect' => [new Response(new PsrResponse(302)), DeliveryFailureKind::Parse],
]);
