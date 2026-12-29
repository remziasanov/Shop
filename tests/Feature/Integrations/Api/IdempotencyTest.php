<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\ApiIdempotencyState;
use App\Models\ApiIdempotencyKey;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\Integrations\Api\ApiWriteResult;
use App\Services\Integrations\Api\ApiWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    apiOn();
    $this->travelTo('2027-02-01 10:00:00');
    [$this->apiToken, $this->token] = apiToken([ApiAbility::StockWrite, ApiAbility::PricesWrite]);
    $this->product = Product::factory()->create(['sku' => 'A-1', 'stock_qty' => 5]);
});

function idempotent(string $key, int $stock): TestResponse
{
    return apiCall(test(), 'PUT', 'stock', test()->token, ['items' => [['sku' => 'A-1', 'stock' => $stock]]], ['Idempotency-Key' => $key]);
}

it('replays the stored answer without writing, also after a cache flush (API-10)', function (): void {
    $first = idempotent('k1', 9)->assertOk()->getContent();
    $this->product->refresh()->forceFill(['stock_qty' => 1])->saveQuietly();
    Cache::flush();

    expect(idempotent('k1', 9)->assertOk()->getContent())->toBe($first)
        ->and($this->product->fresh()->stock_qty)->toBe(1)
        ->and(StockMovement::query()->count())->toBe(1);
});

it('keeps «rest» in the shortened stored answer of a long one (API-10)', function (): void {
    $items = array_fill(0, 200, ['sku' => str_repeat('😀', 100), 'result' => 'not_found']);
    $run = function (Closure $process): JsonResponse {
        $request = Request::create('/api/v1/stock', 'PUT', content: '{"items":[{"sku":"A-1","stock":1}]}');
        $request->headers->set('Idempotency-Key', 'long');

        return app(ApiWrites::class)->run($request, $this->apiToken, $process);
    };

    $first = $run(fn (): ApiWriteResult => new ApiWriteResult($items, 0, false));
    expect(strlen((string) $first->getContent()))->toBeGreaterThan(65535);

    $replay = $run(fn () => throw new LogicException('A replay must not process.'))->getData(true);
    expect($replay['rest'])->toBe('not_processed')
        ->and($replay['items'])->toHaveCount(200)
        ->and($replay['items'][0])->toBe(['result' => 'not_found']);
});

it('refuses the key with another body or route (API-10)', function (): void {
    idempotent('k1', 9)->assertOk();

    idempotent('k1', 8)->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
    apiCall($this, 'PUT', 'prices', $this->token, ['items' => [['sku' => 'A-1', 'stock' => 9]]], ['Idempotency-Key' => 'k1'])->assertStatus(409);
    expect($this->product->fresh()->stock_qty)->toBe(9);
});

it('answers in_progress for an unfinished key and processes it again after 10 minutes (API-10)', function (): void {
    idempotent('k1', 9)->assertOk();
    // As if the request had broken off before storing its answer.
    ApiIdempotencyKey::query()->update(['state' => ApiIdempotencyState::Processing->value, 'response' => null, 'status' => null]);
    $this->product->refresh()->forceFill(['stock_qty' => 5])->saveQuietly();

    $this->travelTo('2027-02-01 10:09:59');
    idempotent('k1', 9)->assertStatus(409)->assertJsonPath('error.code', 'in_progress');

    $this->travelTo('2027-02-01 10:10:01');
    idempotent('k1', 9)->assertOk()->assertJsonPath('items.0.result', 'ok');
    expect($this->product->fresh()->stock_qty)->toBe(9)
        ->and(ApiIdempotencyKey::query()->sole()->state)->toBe(ApiIdempotencyState::Done);
});

it('refuses a key longer than 64 characters and keeps none for a broken body (API-10)', function (): void {
    idempotent(str_repeat('k', 65), 1)->assertStatus(422);
    apiCall($this, 'PUT', 'stock', $this->token, '{oops', ['Idempotency-Key' => 'k2'])->assertStatus(400);

    expect(ApiIdempotencyKey::query()->count())->toBe(0);
});
