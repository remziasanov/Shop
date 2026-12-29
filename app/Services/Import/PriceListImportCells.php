<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Exceptions\ImportRowException;
use App\Models\Import;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\B2b\PriceLists\PriceListRows;
use App\Services\Pricing\ContractPrices;

/**
 * CP-11: the price list cells of a catalog or exchange import row («Цена: прайс код»). A cell sets the price of its
 * quantity, «-» removes it, a blank cell keeps it (or removes it under the «clear» empty-cell policy). Cells of an unknown
 * list never get here (the mapping drops them); a list deleted meanwhile is ignored. Nothing is written while contract
 * prices are off, or without the right of {@see PriceListImportAccess} (a second guard after the mapping).
 */
final class PriceListImportCells
{
    /** @var array<string, int|null> lower-cased code => list id */
    private array $lists = [];

    private ?Import $import = null;

    private ?bool $allowed = null;

    public function __construct(
        private readonly PriceListRows $rows,
        private readonly ContractPrices $contracts,
        private readonly PriceListImportAccess $access,
    ) {}

    /** The import whose cells are applied; nothing is written before it is named. */
    public function forImport(Import $import): void
    {
        $this->import = $import;
        $this->allowed = null;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $byList  cells by lower-cased code
     * @return bool whether any price changed
     */
    public function apply(Product|ProductVariant $item, array $byList, bool $clear): bool
    {
        $this->allowed ??= $this->import !== null && $this->access->allowsImport($this->import);

        if (! $this->allowed || ! $this->contracts->enabled()) {
            return false;
        }

        $productId = $item instanceof ProductVariant ? $item->product_id : $item->id;
        $variantId = $item instanceof ProductVariant ? $item->id : null;
        $changed = false;

        foreach ($byList as $code => $cells) {
            $id = $this->listId((string) $code);

            if ($id === null) {
                continue;
            }

            $wrote = $this->rows->within($id, function (PriceList $list) use ($cells, $clear, $productId, $variantId): bool {
                $any = false;

                foreach ($cells as $cell) {
                    $op = $cell['op'] ?? 'keep';

                    if ($op === 'keep' && ! $clear) {
                        continue;
                    }

                    $result = $this->rows->put($list, $productId, $variantId, (int) ($cell['qty'] ?? 1), $op === 'set' ? (int) $cell['price'] : null);

                    if ($result === 'limit') {
                        throw new ImportRowException(__('b2b.price_lists.errors.rows_limit', ['limit' => PriceListRows::MAX_ROWS]));
                    }

                    $any = $any || $result === 'ok';
                }

                return $any;
            });
            $changed = $changed || $wrote === true;
        }

        return $changed;
    }

    private function listId(string $code): ?int
    {
        if (! array_key_exists($code, $this->lists)) {
            $id = PriceList::query()->whereRaw('lower(code) = ?', [$code])->value('id');
            $this->lists[$code] = $id === null ? null : (int) $id;
        }

        return $this->lists[$code];
    }
}
