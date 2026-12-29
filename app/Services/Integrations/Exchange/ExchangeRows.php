<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\ProductVariant;
use App\Services\Import\MappedRow;
use App\Services\Import\RowIssue;
use App\Services\Import\RowValidationResult;
use App\Settings\IntegrationSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * IX-06: what the analysis does differently for an automatic import, batch by batch: an article of a variant is matched
 * without a «card article» column, an unknown article is noted, a row whose price jumps too far is skipped.
 */
final class ExchangeRows
{
    /** @var array<string, int> current price in kopecks by lower-cased article */
    private array $prices = [];

    /** @var array<string, int> current group price (quantity 1) by «article|group code» */
    private array $groupPrices = [];

    /**
     * Resolve variant articles and load the current prices of a batch.
     *
     * @param  list<MappedRow>  $rows
     * @return list<MappedRow> the rows, a variant row with its card article added
     */
    public function prepare(array $rows): array
    {
        $skus = [];

        foreach ($rows as $row) {
            $sku = trim((string) $row->get('sku'));

            if ($sku !== '') {
                $skus[] = $sku;
            }
        }

        $products = Product::withTrashed()->whereIn('sku', $skus)->get(['id', 'sku', 'base_price']);
        $variants = ProductVariant::query()->whereIn('sku', $skus)->with('product:id,sku,base_price')->get(['id', 'product_id', 'sku', 'base_price']);
        $this->prices = [];
        $this->groupPrices = [];
        $cards = [];
        $known = [];
        $ids = ['product' => [], 'variant' => []];

        foreach ($products as $product) {
            $key = mb_strtolower($product->sku, 'UTF-8');
            $known[$key] = true;
            $this->prices[$key] = Money::fromRubles((string) $product->base_price);
            $ids['product'][$product->id] = $key;
        }

        foreach ($variants as $variant) {
            $key = mb_strtolower($variant->sku, 'UTF-8');

            if (isset($known[$key])) {
                continue;
            }

            $cards[$key] = $variant->product->sku;
            $this->prices[$key] = Money::fromRubles((string) ($variant->base_price ?? $variant->product->base_price));
            $ids['variant'][$variant->id] = $key;
        }

        $this->loadGroupPrices($rows, $ids);

        foreach ($rows as $index => $row) {
            $key = mb_strtolower(trim((string) $row->get('sku')), 'UTF-8');

            if (isset($cards[$key]) && trim((string) $row->get('parent_sku')) === '') {
                $rows[$index] = new MappedRow(['parent_sku' => $cards[$key]] + $row->values, $row->attributes, $row->options, $row->groupPrices);
            }
        }

        return $rows;
    }

    /**
     * @return array{0: RowValidationResult, 1: bool} the result with the notes, and whether the row is skipped
     */
    public function inspect(RowValidationResult $result): array
    {
        $sku = (string) ($result->values['sku'] ?? '');

        if ($result->errors !== [] || $sku === '') {
            return [$result, false];
        }

        if ($result->action === RowValidationResult::ACTION_SKIP) {
            return [$result->withIssues([], [new RowIssue('sku', __('integrations.exchange.notes.sku_column'), __('integrations.exchange.notes.unknown_sku'), $sku)]), false];
        }

        if ($result->action !== RowValidationResult::ACTION_UPDATE || ! $this->jumps($result, mb_strtolower($sku, 'UTF-8'))) {
            return [$result, false];
        }

        $note = new RowIssue('price', __('integrations.exchange.notes.price_column'), __('integrations.exchange.notes.price_jump'), $sku);

        return [new RowValidationResult($result->errors, [...$result->warnings, $note], $result->values, $result->attributes, RowValidationResult::ACTION_SKIP, $result->options), true];
    }

    private function jumps(RowValidationResult $result, string $sku): bool
    {
        $percent = app(IntegrationSettings::class)->exchange_max_price_change_percent;
        $tooFar = static fn (int $old, int $new): bool => $old > 0 && abs($new - $old) * 100 > $percent * $old;
        $price = $result->values['price'] ?? null;

        if (is_int($price) && isset($this->prices[$sku]) && $tooFar($this->prices[$sku], $price)) {
            return true;
        }

        foreach ((array) ($result->values['group_prices'] ?? []) as $cell) {
            $current = $this->groupPrices[$sku.'|'.(($cell['list'] ?? false) === true ? 'pl:' : '').mb_strtolower((string) ($cell['code'] ?? ''), 'UTF-8')] ?? null;

            if ($current !== null && ($cell['op'] ?? '') === 'set' && (int) ($cell['qty'] ?? 1) === 1 && $tooFar($current, (int) $cell['price'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<MappedRow>  $rows
     * @param  array{product: array<int, string>, variant: array<int, string>}  $ids
     */
    private function loadGroupPrices(array $rows, array $ids): void
    {
        if (($rows[0]->groupPrices ?? []) === []) {
            return;
        }

        // CP-11: the current prices of the price lists the file names, for the jump check.
        $lists = [];

        foreach ($rows[0]->groupPrices as $cell) {
            if (($cell['list'] ?? false) === true) {
                $lists[] = $cell['code'];
            }
        }

        foreach (['variant_id' => $ids['variant'], 'product_id' => $ids['product']] as $column => $names) {
            if ($names === []) {
                continue;
            }

            if ($lists !== []) {
                $this->loadListPrices($lists, $column, $names);
            }

            $query = ProductPriceTier::query()->with('group:id,code')->where('min_qty', 1)->whereIn($column, array_keys($names));

            if ($column === 'product_id') {
                $query->whereNull('variant_id');
            }

            foreach ($query->get() as $tier) {
                $sku = $names[(int) $tier->getAttribute($column)];
                $this->groupPrices[$sku.'|'.mb_strtolower($tier->group->code, 'UTF-8')] = Money::fromRubles((string) $tier->price);
            }
        }
    }

    /**
     * @param  list<string>  $codes  lower-cased price list codes
     * @param  'product_id'|'variant_id'  $column
     * @param  array<int, string>  $names  id => lower-cased article
     */
    private function loadListPrices(array $codes, string $column, array $names): void
    {
        $query = PriceListItem::query()->with('priceList:id,code')->where('min_qty', 1)->whereIn($column, array_keys($names))
            ->whereIn('price_list_id', PriceList::query()->whereIn(DB::raw('lower(code)'), array_unique($codes))->select('id'));

        if ($column === 'product_id') {
            $query->whereNull('variant_id');
        }

        foreach ($query->get() as $row) {
            $sku = $names[(int) $row->getAttribute($column)];
            $this->groupPrices[$sku.'|pl:'.mb_strtolower((string) $row->priceList?->code, 'UTF-8')] = Money::fromRubles((string) $row->price);
        }
    }
}
