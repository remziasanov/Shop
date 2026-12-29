<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\ImportField;
use App\Models\CustomerGroup;
use App\Models\PriceList;
use App\Services\Pricing\ContractPrices;
use Closure;

/**
 * Checks the group price columns of a mapping against the customer groups (GP-15): the code is compared without regard
 * to case, a column of an unknown code is ignored and reported (one warning per column). Price list columns (CP-11) are
 * dropped altogether without the right to manage price lists, with a warning that says nothing about the code.
 */
final class GroupPriceColumns
{
    /** @var array<string, array<string, true>> */
    private array $codes = [];

    /**
     * @param  array<int, string|null>  $mapping
     * @param  list<string|null>  $headers
     * @param  Closure(): bool  $mayWriteLists  asked only when the mapping has a price list column
     * @return array{mapping: array<int, string|null>, warnings: list<string>}
     */
    public function filter(array $mapping, array $headers, Closure $mayWriteLists): array
    {
        $warnings = [];
        $lists = null;

        foreach ($mapping as $index => $target) {
            $groupPrice = ImportField::priceColumnTarget($target);

            if ($groupPrice === null) {
                continue;
            }

            if ($groupPrice['list'] && ! ($lists ??= $mayWriteLists())) {
                $mapping[$index] = null;
                $warnings[] = __('b2b.price_lists.import.forbidden', [
                    'header' => (string) ($headers[$index] ?? ColumnMapper::fieldLabel((string) $target)),
                ]);

                continue;
            }

            if (isset($this->codes($groupPrice['list'])[$groupPrice['code']])) {
                continue;
            }

            $mapping[$index] = null;
            $warnings[] = __($groupPrice['list'] ? 'b2b.price_lists.import.unknown_list' : 'admin_group_prices.import.unknown_group', [
                'header' => (string) ($headers[$index] ?? ColumnMapper::fieldLabel((string) $target)),
                'code' => $groupPrice['code'],
            ]);
        }

        return ['mapping' => $mapping, 'warnings' => $warnings];
    }

    /**
     * Lower-cased codes of the customer groups or of the price lists (none while contract prices are off, CP-11).
     *
     * @return array<string, true>
     */
    private function codes(bool $lists): array
    {
        $key = $lists ? 'lists' : 'groups';

        if (! isset($this->codes[$key])) {
            $this->codes[$key] = [];
            $codes = match (true) {
                ! $lists => CustomerGroup::query()->pluck('code'),
                app(ContractPrices::class)->enabled() => PriceList::query()->pluck('code'),
                default => collect(),
            };

            foreach ($codes as $code) {
                $this->codes[$key][mb_strtolower((string) $code, 'UTF-8')] = true;
            }
        }

        return $this->codes[$key];
    }
}
