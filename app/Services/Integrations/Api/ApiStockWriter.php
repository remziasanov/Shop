<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Models\ApiToken;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\DB;

/**
 * API-07: absolute stock values, one transaction and one {@see StockService::setStock()} call per row. The checks run
 * under the same row locks: setStock() would start tracking an untracked unit silently and throw on a card or a bundle.
 * Stock below the reserve is accepted, as in the import. Relative changes (`delta`) are not accepted (API-14).
 */
final class ApiStockWriter
{
    public const MAX_STOCK = 999999;

    public function __construct(
        private readonly StockService $stock,
        private readonly ApiSkuIndex $index,
        private readonly ApiIndexNow $indexNow,
    ) {}

    /**
     * @param  list<mixed>  $rows
     */
    public function write(ApiToken $token, array $rows, ApiWriteBudget $budget): ApiWriteResult
    {
        $units = $this->index->find(array_values(array_filter(array_map(ApiSkuIndex::skuOf(...), $rows), fn (?string $sku): bool => $sku !== null)));
        $context = new StockContext(
            reason: StockMovementReason::Api,
            actor: StatusChangeSource::Api,
            documentType: StockDocumentType::Api,
            documentId: $token->id,
            documentNumber: $token->name,
            comment: __('api.source', ['name' => $token->name]),
        );
        $items = [];
        $changed = [];
        $complete = true;

        foreach ($rows as $row) {
            if ($budget->spent()) {
                $complete = false;

                break;
            }

            $sku = ApiSkuIndex::skuOf($row);
            $value = is_object($row) ? ($row->stock ?? null) : null;

            if ($sku === null || ! is_int($value) || $value < 0 || $value > self::MAX_STOCK || property_exists($row, 'delta')) {
                $items[] = ['sku' => ApiSkuIndex::echoOf($row), 'result' => 'invalid'];

                continue;
            }

            $ids = $units[mb_strtolower($sku)] ?? null;
            $result = $ids === null ? 'not_found' : DB::transaction(fn (): string => $this->apply($ids, $sku, $value, $context), 3);

            if ($result === 'ok' && $ids !== null) {
                $changed[] = $ids['product'];
            }

            $items[] = ['sku' => $sku, 'result' => $result];
        }

        $this->indexNow->queue($changed);

        return new ApiWriteResult($items, count($changed), $complete);
    }

    /**
     * @param  array{product: int, variant: int|null}  $ids
     */
    private function apply(array $ids, string $sku, int $value, StockContext $context): string
    {
        $locked = $this->index->lock($ids, $sku);

        if ($locked === null) {
            return 'not_found';
        }

        $unit = $locked['variant'] ?? $locked['product'];

        if ($locked['variant'] === null && $locked['product']->has_variants) {
            return 'is_card';
        }

        if ($locked['product']->isBundle()) {
            return 'is_bundle';
        }

        if ($unit->stock_qty === null) {
            return 'not_tracked';
        }

        if ($unit->stock_qty === $value) {
            return 'unchanged';
        }

        $this->stock->setStock($unit, $value, $context);

        return 'ok';
    }
}
