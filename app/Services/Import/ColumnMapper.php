<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\CategorySheetField;
use App\Enums\ImportField;
use App\Services\Pricing\ContractPrices;

/**
 * Header => field mapping (IM-03, TZ appendix A).
 *
 * Mapping format (stored in `imports.mapping`): an array indexed by column number, the value is a
 * {@see ImportField} key, "attr:<Name>" for a characteristic column, or null for an ignored column.
 * When two columns resolve to the same target the first one wins, the others are ignored and reported.
 */
final class ColumnMapper
{
    /** Matches «Х: Цвет», «x: Цвет» (Cyrillic or Latin X) and «Характеристика: Цвет». */
    private const ATTRIBUTE_PATTERN = '/^\s*(?:[ХхXx]|характеристика)\s*:\s*(.*?)\s*$/iu';

    /** Matches «Опция: Цвет», «Вариант: Цвет» and «Option: Цвет» (VR-16). */
    private const OPTION_PATTERN = '/^\s*(?:опция|вариант|option)\s*:\s*(.*?)\s*$/iu';

    /** Matches «Цена: opt», «Цена: opt от 10», «price: opt from 10» (GP-15): the group code and the optional quantity. */
    private const GROUP_PRICE_PATTERN = '/^\s*(?:цена|price)\s*:\s*([a-z0-9][a-z0-9-]*)(?:\s+(?:от|from)\s+(\d{1,9}))?\s*$/iu';

    /** Matches «Цена: прайс wholesale-1», «Цена: прайс wholesale-1 от 10» (CP-11): the price list code and the quantity. */
    private const PRICE_LIST_PATTERN = '/^\s*(?:цена|price)\s*:\s*(?:прайс|price-list)\s+([a-z0-9][a-z0-9_-]{0,63})(?:\s+(?:от|from)\s+(\d{1,9}))?\s*$/iu';

    /** @var array<string, string>|null normalized synonym => ImportField key */
    private ?array $productLookup = null;

    /** @var array<string, string>|null normalized synonym => CategorySheetField key */
    private ?array $categoryLookup = null;

    /**
     * @param  list<string|null>  $headers
     * @return array<int, string|null>
     */
    public function autoMap(array $headers): array
    {
        return $this->autoMapWithWarnings($headers)->mapping;
    }

    /**
     * @param  list<string|null>  $headers
     */
    public function autoMapWithWarnings(array $headers): MappingResult
    {
        $raw = [];

        foreach ($headers as $index => $header) {
            $raw[$index] = $this->resolveProductHeader((string) $header);
        }

        return $this->dedupe($raw, $headers);
    }

    /**
     * Auto mapping for the «Категории» sheet: column index => {@see CategorySheetField} key or null.
     *
     * @param  list<string|null>  $headers
     * @return array<int, string|null>
     */
    public function autoMapCategories(array $headers): array
    {
        $raw = [];

        foreach ($headers as $index => $header) {
            $raw[$index] = $this->categoryLookup()[HeaderNormalizer::normalize((string) $header)] ?? null;
        }

        return $this->dedupe($raw, $headers)->mapping;
    }

    /**
     * Enforce "one column per target": keep the first column, ignore the repeats. Use it also for
     * mappings edited by the user. Unknown keys are ignored as well.
     *
     * @param  array<int, string|null>  $mapping
     * @param  list<string|null>  $headers
     */
    public function dedupe(array $mapping, array $headers = []): MappingResult
    {
        $result = [];
        $duplicates = [];
        $taken = [];

        ksort($mapping);

        foreach ($mapping as $index => $field) {
            $index = (int) $index;

            // WD-06: a column of a switched off feature (also from a remembered mapping) is not used.
            if ($field === null || $field === '' || ImportField::tryFrom($field)?->isAvailable() === false) {
                $result[$index] = null;

                continue;
            }

            if (isset($taken[$field])) {
                $result[$index] = null;
                $duplicates[] = [
                    'column' => $index,
                    'header' => (string) ($headers[$index] ?? ''),
                    'field' => $field,
                    'first' => $taken[$field],
                ];

                continue;
            }

            $taken[$field] = $index;
            $result[$index] = $field;
        }

        return new MappingResult($result, $duplicates);
    }

    /**
     * Apply a mapping to a raw row.
     *
     * @param  list<string|null>  $row
     * @param  array<int, string|null>  $mapping
     */
    public function mapRow(array $row, array $mapping): MappedRow
    {
        $values = [];
        $attributes = [];
        $options = [];
        $groupPrices = [];

        foreach ($mapping as $index => $target) {
            if ($target === null || $target === '') {
                continue;
            }

            $cell = $row[(int) $index] ?? null;
            $groupPrice = ImportField::priceColumnTarget($target);

            if ($groupPrice !== null) {
                $groupPrices[] = ['key' => $target, 'code' => $groupPrice['code'], 'qty' => $groupPrice['qty'], 'value' => $cell === null || trim($cell) === '' ? null : trim($cell)]
                    + ($groupPrice['list'] ? ['list' => true] : []);

                continue;
            }

            $optionName = ImportField::optionName($target);

            if ($optionName !== null) {
                if ($cell !== null && trim($cell) !== '') {
                    $options[] = ['name' => $optionName, 'value' => $cell];
                }

                continue;
            }

            $name = ImportField::attributeName($target);

            if ($name !== null) {
                if ($cell !== null && $cell !== '') {
                    $attributes[] = ['name' => $name, 'value' => $cell];
                }

                continue;
            }

            $values[$target] = $cell === '' ? null : $cell;
        }

        return new MappedRow($values, $attributes, $options, $groupPrices);
    }

    /**
     * Same as {@see mapRow()} for the «Категории» sheet; returns field key => raw cell text.
     *
     * @param  list<string|null>  $row
     * @param  array<int, string|null>  $mapping
     * @return array<string, string|null>
     */
    public function mapCategoryRow(array $row, array $mapping): array
    {
        $values = [];

        foreach ($mapping as $index => $target) {
            if ($target === null || $target === '') {
                continue;
            }

            $cell = $row[(int) $index] ?? null;
            $values[$target] = $cell === '' ? null : $cell;
        }

        return $values;
    }

    /**
     * Whether a mapping assigns the given field to some column.
     *
     * @param  array<int, string|null>  $mapping
     */
    public function isMapped(array $mapping, ImportField $field): bool
    {
        return in_array($field->value, $mapping, true);
    }

    /**
     * Characteristic name of a header ("Х: Цвет" => "Цвет"), null when it is not a characteristic column.
     */
    public static function attributeNameFromHeader(string $header): ?string
    {
        if (preg_match(self::ATTRIBUTE_PATTERN, $header, $m) === 1 && $m[1] !== '') {
            return $m[1];
        }

        return null;
    }

    /**
     * Option name of a header ("Опция: Цвет" => "Цвет"), null when it is not an option column (VR-16).
     */
    public static function optionNameFromHeader(string $header): ?string
    {
        if (preg_match(self::OPTION_PATTERN, $header, $m) === 1 && $m[1] !== '') {
            return $m[1];
        }

        return null;
    }

    /**
     * Mapping value of a group price header («Цена: opt от 10» => "gp:opt:10"), null when it is not one (GP-15).
     */
    public static function groupPriceKeyFromHeader(string $header): ?string
    {
        if (preg_match(self::GROUP_PRICE_PATTERN, $header, $m) !== 1) {
            return null;
        }

        return ImportField::groupPriceKey($m[1], isset($m[2]) ? (int) $m[2] : null);
    }

    /**
     * Header of a group price column as the export writes it: «Цена: opt», «Цена: opt от 10».
     */
    public static function groupPriceHeader(string $code, ?int $qty = null): string
    {
        return $qty === null || $qty <= 1
            ? __('admin_group_prices.import.column', ['code' => $code])
            : __('admin_group_prices.import.column_tier', ['code' => $code, 'qty' => $qty]);
    }

    /**
     * Mapping value of a price list header («Цена: прайс opt-1 от 10» => "pl:opt-1:10"), null when it is not one or contract
     * prices are off (CP-11).
     */
    public static function priceListKeyFromHeader(string $header): ?string
    {
        if (preg_match(self::PRICE_LIST_PATTERN, $header, $m) !== 1 || ! app(ContractPrices::class)->enabled()) {
            return null;
        }

        return ImportField::priceListKey($m[1], isset($m[2]) ? (int) $m[2] : null);
    }

    /** «Цена: прайс opt-1», «Цена: прайс opt-1 от 10». */
    public static function priceListHeader(string $code, ?int $qty = null): string
    {
        return $qty === null || $qty <= 1
            ? __('b2b.price_lists.import.column', ['code' => $code])
            : __('b2b.price_lists.import.column_tier', ['code' => $code, 'qty' => $qty]);
    }

    /**
     * Human-readable label of a mapping target for messages.
     */
    public static function fieldLabel(string $target): string
    {
        $groupPrice = ImportField::priceColumnTarget($target);

        if ($groupPrice !== null) {
            return $groupPrice['list'] ? self::priceListHeader($groupPrice['code'], $groupPrice['qty']) : self::groupPriceHeader($groupPrice['code'], $groupPrice['qty']);
        }

        $option = ImportField::optionName($target);

        if ($option !== null) {
            return __('admin_variants.import.option_column', ['name' => $option]);
        }

        $name = ImportField::attributeName($target);

        if ($name !== null) {
            return __('import.mapping.attribute', ['name' => $name]);
        }

        return ImportField::tryFrom($target)?->label() ?? $target;
    }

    private function resolveProductHeader(string $header): ?string
    {
        $option = self::optionNameFromHeader($header);

        if ($option !== null) {
            return ImportField::optionKey($option);
        }

        $groupPrice = self::groupPriceKeyFromHeader($header) ?? self::priceListKeyFromHeader($header);

        if ($groupPrice !== null) {
            return $groupPrice;
        }

        $name = self::attributeNameFromHeader($header);

        if ($name !== null) {
            return ImportField::attributeKey($name);
        }

        $field = $this->productLookup()[HeaderNormalizer::normalize($header)] ?? null;

        return $field !== null && ImportField::tryFrom($field)?->isAvailable() === false ? null : $field;
    }

    /**
     * @return array<string, string>
     */
    private function productLookup(): array
    {
        return $this->productLookup ??= $this->buildLookup(ImportField::cases());
    }

    /**
     * @return array<string, string>
     */
    private function categoryLookup(): array
    {
        return $this->categoryLookup ??= $this->buildLookup(CategorySheetField::cases());
    }

    /**
     * @param  list<ImportField|CategorySheetField>  $cases
     * @return array<string, string>
     */
    private function buildLookup(array $cases): array
    {
        $lookup = [];

        foreach ($cases as $case) {
            foreach ($case->synonyms() as $synonym) {
                $key = HeaderNormalizer::normalize($synonym);

                if ($key !== '') {
                    // The first definition wins if two fields ever share a synonym.
                    $lookup[$key] ??= (string) $case->value;
                }
            }
        }

        return $lookup;
    }
}
