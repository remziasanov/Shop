<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\BundlePriceMode;
use App\Enums\CategorySheetField;
use App\Enums\ImportField;
use App\Enums\ImportMode;
use App\Enums\SalesMode;
use App\Models\Category;
use App\Services\Bundles\BundleFeatures;
use App\Services\Delivery\Measure;
use App\Support\Money;
use InvalidArgumentException;

/**
 * Row checks of the import (IM-07). Pure: knows nothing about the database; whether the product exists
 * is passed in, duplicates are tracked in the caller-owned `$seenSkus` map.
 */
final class RowValidator
{
    public const MAX_SKU = 100;

    public const MAX_NAME = 500;

    public const MAX_BRAND = 255;

    public const MAX_UNIT = 20;

    public const MAX_META = 255;

    public const MAX_SHORT_DESCRIPTION = 500;

    public const MAX_CATEGORY_NAME = 255;

    public const MAX_PHOTO = 2048;

    public const MAX_ATTRIBUTE_NAME = 255;

    public const MAX_ATTRIBUTE_VALUE = 1000;

    public const MAX_BARCODE = 32;

    public const MAX_OPTION_NAME = 100;

    public const MAX_OPTION_VALUE = 150;

    public function __construct(private readonly ValueParser $parser = new ValueParser) {}

    /**
     * Validate one mapped row.
     *
     * @param  bool  $productExists  a product (also a soft-deleted one) with this SKU is already in the catalog
     * @param  array<string, int>  $seenSkus  by reference: lower-cased SKU => row number of its first occurrence;
     *                                        updated by this call (also for invalid rows)
     * @param  int  $rowNumber  source row number (used for the duplicate message and the map)
     */
    public function validate(
        MappedRow $row,
        ImportMode $mode,
        bool $productExists,
        array &$seenSkus,
        string $categorySeparator = '/',
        int $rowNumber = 0,
    ): RowValidationResult {
        // VR-16: a row with «Артикул карточки» is a variant of that card; `$productExists` then means the variant exists.
        if ($this->text($row->get('parent_sku')) !== null) {
            $variant = $this->validateVariant($row, $mode, $productExists, $seenSkus, $rowNumber);

            // BN-04: a bundle has no variants.
            return $this->text($row->get(ImportField::Composition->value)) === null ? $variant : $variant->withIssues([
                new RowIssue(ImportField::Composition->value, ImportField::Composition->label(), __('import.errors.composition_variant'), $row->get(ImportField::Composition->value)),
            ]);
        }

        $errors = [];
        $warnings = [];
        $values = [];
        $pricesOnly = $mode === ImportMode::PricesStock;
        $isNew = ! $productExists;

        $error = function (ImportField $field, string $message, ?string $value = null) use (&$errors): void {
            $errors[] = new RowIssue($field->value, $field->label(), $message, $value);
        };

        // SKU: required, length, uniqueness within the file.
        $sku = $this->text($row->get('sku'));

        if ($sku === null) {
            $error(ImportField::Sku, __('import.errors.required', ['field' => ImportField::Sku->label()]));
        } else {
            $values['sku'] = $sku;

            if (mb_strlen($sku) > self::MAX_SKU) {
                $error(ImportField::Sku, __('import.errors.too_long', ['field' => ImportField::Sku->label(), 'max' => self::MAX_SKU]), $sku);
            }

            $key = mb_strtolower($sku, 'UTF-8');

            if (isset($seenSkus[$key])) {
                $error(ImportField::Sku, __('import.errors.duplicate_sku', ['row' => $seenSkus[$key]]), $sku);
            } else {
                $seenSkus[$key] = $rowNumber;
            }
        }

        // Prices and stock (the only fields considered in "prices and stock" mode).
        $price = $this->parsed($row, ImportField::Price, fn (?string $v): ?int => $this->parser->price($v), $values, $errors);
        $this->parsed($row, ImportField::CostPrice, fn (?string $v): ?int => $this->parser->price($v), $values, $errors);
        $oldPrice = $this->parsed($row, ImportField::OldPrice, fn (?string $v): ?int => $this->parser->price($v), $values, $errors);
        $this->parsed($row, ImportField::Stock, fn (?string $v): ?int => $this->parser->stock($v), $values, $errors);

        $this->groupPrices($row, $values, $errors);

        if ($price !== null && $oldPrice !== null && $oldPrice > 0 && $oldPrice <= $price) {
            $warnings[] = new RowIssue(ImportField::OldPrice->value, ImportField::OldPrice->label(), __('import.warnings.old_price_not_greater'), $row->get('old_price'));
        }

        if ($pricesOnly) {
            if ($productExists && ! $this->hasAny($row, [ImportField::Price, ImportField::CostPrice, ImportField::OldPrice, ImportField::Stock])) {
                $warnings[] = new RowIssue('', '', __('import.warnings.nothing_to_update'));
            }

            return new RowValidationResult($errors, $warnings, $values, [], $this->action($errors, $productExists, $mode));
        }

        // Product data.
        $this->stringField($row, ImportField::Name, self::MAX_NAME, $values, $errors);
        $this->stringField($row, ImportField::Brand, self::MAX_BRAND, $values, $errors);
        $this->stringField($row, ImportField::Unit, self::MAX_UNIT, $values, $errors);
        $this->stringField($row, ImportField::ShortDescription, self::MAX_SHORT_DESCRIPTION, $values, $errors);
        $this->stringField($row, ImportField::MetaTitle, self::MAX_META, $values, $errors);
        $this->stringField($row, ImportField::MetaDescription, self::MAX_META, $values, $errors);

        if ($row->has('description')) {
            $values['description'] = $this->text($row->get('description'));
        }

        $this->measures($row, $values, $errors);
        $this->category($row, $categorySeparator, $values, $errors);
        $this->photos($row, $values, $errors);

        foreach ([ImportField::Active, ImportField::Featured, ImportField::New, ImportField::PriceOnRequest] as $field) {
            $this->parsed($row, $field, fn (?string $v): ?bool => $this->parser->bool($v), $values, $errors);
        }

        $this->parsed($row, ImportField::Sort, fn (?string $v): ?int => $this->parser->integer($v), $values, $errors);
        $this->parsed($row, ImportField::LowStock, fn (?string $v): ?int => $this->parser->stock($v), $values, $errors);

        if ($row->has('sales_mode')) {
            try {
                $parsedMode = $this->parser->salesMode($row->get('sales_mode'));
                $values['sales_mode'] = $parsedMode instanceof SalesMode ? $parsedMode->value : $parsedMode;
            } catch (ValueParseException $e) {
                $error(ImportField::SalesMode, $e->getMessage(), $row->get('sales_mode'));
            }
        }

        if ($row->has('age')) {
            try {
                $values['age'] = $this->parser->age($row->get('age'));
            } catch (ValueParseException $e) {
                $error(ImportField::Age, $e->getMessage(), $row->get('age'));
            }
        }

        $this->bundle($row, $values, $errors);

        // BN-52: a discount alone changes an existing bundle; a new article needs a composition to be one.
        if ($isNew && isset($values['bundle_discount']) && $this->text($row->get(ImportField::Composition->value)) === null) {
            $warnings[] = new RowIssue(ImportField::BundleDiscount->value, ImportField::BundleDiscount->label(), __('import.warnings.bundle_discount_ignored'), $row->get(ImportField::BundleDiscount->value));
        }

        // Required for a new product; a bundle with a discount takes its price from the composition (BN-52).
        if ($isNew) {
            $calculated = ($values['composition'] ?? null) !== null && ($values['bundle_discount'] ?? null) !== null;

            foreach ([ImportField::Name, ImportField::Category, ...($calculated ? [] : [ImportField::Price])] as $field) {
                $blank = match ($field) {
                    ImportField::Category => array_key_exists('category', $values)
                        ? $values['category'] === []
                        : $this->text($row->get('category')) === null,
                    default => $this->text($row->get($field->value)) === null,
                };

                if ($blank) {
                    $error($field, __('import.errors.required_new', ['field' => $field->label()]));
                }
            }
        }

        // Characteristics.
        $attributes = [];

        foreach ($row->attributes as $attribute) {
            if (mb_strlen($attribute['name']) > self::MAX_ATTRIBUTE_NAME || mb_strlen($attribute['value']) > self::MAX_ATTRIBUTE_VALUE) {
                $max = mb_strlen($attribute['name']) > self::MAX_ATTRIBUTE_NAME ? self::MAX_ATTRIBUTE_NAME : self::MAX_ATTRIBUTE_VALUE;
                $errors[] = new RowIssue(
                    ImportField::attributeKey($attribute['name']),
                    ColumnMapper::fieldLabel(ImportField::attributeKey($attribute['name'])),
                    __('import.errors.too_long', ['field' => $attribute['name'], 'max' => $max]),
                    $attribute['value'],
                );

                continue;
            }

            $attributes[] = $attribute;
        }

        return new RowValidationResult($errors, $warnings, $values, $attributes, $this->action($errors, $productExists, $mode));
    }

    /**
     * BN-52: `composition` = list of «артикул×количество» entries, `bundle_discount` = `['mode' => percent|amount,
     * 'value' => …]`; a blank cell gives null. The articles are looked up by the import step.
     *
     * @param  array<string, mixed>  $values
     * @param  list<RowIssue>  $errors
     */
    private function bundle(MappedRow $row, array &$values, array &$errors): void
    {
        $composition = $this->text($row->get(ImportField::Composition->value));

        if ($composition !== null) {
            $entries = array_values(array_filter(array_map(trim(...), preg_split('/[;\r\n]+/u', $composition) ?: []), fn (string $entry): bool => $entry !== ''));

            // BN-70: «CARD[A|B|…]» names up to as many articles as a row may offer.
            $tooLong = fn (string $entry): bool => mb_strlen($entry) > (preg_match('/\[.*\]/u', $entry) === 1
                ? (BundleFeatures::MAX_CHOICE_VARIANTS_LIMIT + 1) * (self::MAX_SKU + 1) + 8
                : self::MAX_SKU + 8);

            if ($entries === [] || count($entries) > BundleFeatures::MAX_ITEMS_LIMIT || array_filter($entries, $tooLong) !== []) {
                $errors[] = new RowIssue(ImportField::Composition->value, ImportField::Composition->label(), __('import.errors.composition', ['max' => BundleFeatures::MAX_ITEMS_LIMIT]), $composition);
            } else {
                $values['composition'] = $entries;
            }
        }

        $discount = $this->text($row->get(ImportField::BundleDiscount->value));

        if ($discount === null) {
            return;
        }

        if (preg_match('/^(\d{1,10}(?:[.,]\d{1,2})?)\s*(%?)$/u', preg_replace('/[\s\x{00A0}](?=\d)/u', '', $discount) ?? $discount, $match) !== 1
            || ($match[2] === '%' && bccomp(str_replace(',', '.', $match[1]), '99.99', 2) > 0)) {
            $errors[] = new RowIssue(ImportField::BundleDiscount->value, ImportField::BundleDiscount->label(), __('import.errors.bundle_discount'), $discount);

            return;
        }

        $values['bundle_discount'] = [
            'mode' => $match[2] === '%' ? BundlePriceMode::Percent->value : BundlePriceMode::Amount->value,
            'value' => str_replace(',', '.', $match[1]),
        ];
    }

    /**
     * Validate a variant row (VR-16): its own article, the card's article, barcode, option cells, prices, stock,
     * activity, order and photos. Name, category and the other card fields are inherited from the card (VR-17), whatever
     * the row contains in them. Whether the card exists, the axes and the kind of the article are checked by the analyzer
     * ({@see VariantImportChecker}), which knows the file and the database.
     *
     * @param  bool  $variantExists  a variant (also a soft-deleted one) with this article is already in the catalog
     * @param  array<string, int>  $seenSkus  by reference, see {@see validate()}
     */
    private function validateVariant(MappedRow $row, ImportMode $mode, bool $variantExists, array &$seenSkus, int $rowNumber): RowValidationResult
    {
        $errors = [];
        $warnings = [];
        $values = [];
        $pricesOnly = $mode === ImportMode::PricesStock;

        $error = function (ImportField $field, string $message, ?string $value = null) use (&$errors): void {
            $errors[] = new RowIssue($field->value, $field->label(), $message, $value);
        };

        $sku = $this->text($row->get('sku'));

        if ($sku === null) {
            $error(ImportField::Sku, __('import.errors.required', ['field' => ImportField::Sku->label()]));
        } else {
            $values['sku'] = $sku;

            if (mb_strlen($sku) > self::MAX_SKU) {
                $error(ImportField::Sku, __('import.errors.too_long', ['field' => ImportField::Sku->label(), 'max' => self::MAX_SKU]), $sku);
            }

            $key = mb_strtolower($sku, 'UTF-8');

            if (isset($seenSkus[$key])) {
                $error(ImportField::Sku, __('import.errors.duplicate_sku', ['row' => $seenSkus[$key]]), $sku);
            } else {
                $seenSkus[$key] = $rowNumber;
            }
        }

        $parent = (string) $this->text($row->get('parent_sku'));
        $values['parent_sku'] = $parent;

        if (mb_strlen($parent) > self::MAX_SKU) {
            $error(ImportField::ParentSku, __('import.errors.too_long', ['field' => ImportField::ParentSku->label(), 'max' => self::MAX_SKU]), $parent);
        } elseif ($sku !== null && mb_strtolower($parent, 'UTF-8') === mb_strtolower($sku, 'UTF-8')) {
            $error(ImportField::ParentSku, __('admin_variants.import.parent_is_self'), $parent);
        }

        $price = $this->parsed($row, ImportField::Price, fn (?string $v): ?int => $this->parser->price($v), $values, $errors);
        $this->parsed($row, ImportField::CostPrice, fn (?string $v): ?int => $this->parser->price($v), $values, $errors);
        $oldPrice = $this->parsed($row, ImportField::OldPrice, fn (?string $v): ?int => $this->parser->price($v), $values, $errors);
        $this->parsed($row, ImportField::Stock, fn (?string $v): ?int => $this->parser->stock($v), $values, $errors);

        $this->groupPrices($row, $values, $errors);

        if ($price !== null && $oldPrice !== null && $oldPrice > 0 && $oldPrice <= $price) {
            $warnings[] = new RowIssue(ImportField::OldPrice->value, ImportField::OldPrice->label(), __('import.warnings.old_price_not_greater'), $row->get('old_price'));
        }

        if ($pricesOnly) {
            if ($variantExists && ! $this->hasAny($row, [ImportField::Price, ImportField::CostPrice, ImportField::OldPrice, ImportField::Stock])) {
                $warnings[] = new RowIssue('', '', __('import.warnings.nothing_to_update'));
            }

            return new RowValidationResult($errors, $warnings, $values, [], $this->action($errors, $variantExists, $mode));
        }

        if ($row->has('barcode')) {
            $barcode = $this->text($row->get('barcode'));

            if ($barcode !== null && mb_strlen($barcode) > self::MAX_BARCODE) {
                $error(ImportField::Barcode, __('import.errors.too_long', ['field' => ImportField::Barcode->label(), 'max' => self::MAX_BARCODE]), $barcode);
            } else {
                $values['barcode'] = $barcode;
            }
        }

        foreach ([ImportField::Active] as $field) {
            $this->parsed($row, $field, fn (?string $v): ?bool => $this->parser->bool($v), $values, $errors);
        }

        $this->parsed($row, ImportField::Sort, fn (?string $v): ?int => $this->parser->integer($v), $values, $errors);
        $this->parsed($row, ImportField::LowStock, fn (?string $v): ?int => $this->parser->stock($v), $values, $errors);
        $this->measures($row, $values, $errors);
        $this->photos($row, $values, $errors);

        $options = [];

        foreach ($row->options as $cell) {
            $name = trim($cell['name']);
            $value = trim($cell['value']);

            if (mb_strlen($name) > self::MAX_OPTION_NAME || mb_strlen($value) > self::MAX_OPTION_VALUE) {
                $max = mb_strlen($name) > self::MAX_OPTION_NAME ? self::MAX_OPTION_NAME : self::MAX_OPTION_VALUE;
                $errors[] = new RowIssue(
                    ImportField::optionKey($cell['name']),
                    ColumnMapper::fieldLabel(ImportField::optionKey($cell['name'])),
                    __('import.errors.too_long', ['field' => $name, 'max' => $max]),
                    $value,
                );

                continue;
            }

            $options[] = ['name' => $name, 'value' => $value];
        }

        return new RowValidationResult($errors, $warnings, $values, [], $this->action($errors, $variantExists, $mode), $options);
    }

    /**
     * Validate a row of the «Категории» sheet.
     *
     * @param  array<string, string|null>  $values  field key => raw cell (see ColumnMapper::mapCategoryRow)
     * @return array{errors: list<RowIssue>, values: array<string, mixed>}
     */
    public function validateCategory(array $values, string $separator = '/'): array
    {
        $errors = [];
        $out = [];

        $error = function (CategorySheetField $field, string $message, ?string $value = null) use (&$errors): void {
            $errors[] = new RowIssue($field->value, $field->label(), $message, $value);
        };

        $parts = $this->parser->categoryPath($values['path'] ?? null, $separator);

        if ($parts === []) {
            $error(CategorySheetField::Path, __('import.errors.required', ['field' => CategorySheetField::Path->label()]));
        } elseif (count($parts) > Category::MAX_DEPTH) {
            $error(CategorySheetField::Path, __('import.errors.category_too_deep', ['max' => Category::MAX_DEPTH]), $values['path'] ?? null);
        } else {
            foreach ($parts as $part) {
                if (mb_strlen($part) > self::MAX_CATEGORY_NAME) {
                    $error(CategorySheetField::Path, __('import.errors.too_long', ['field' => CategorySheetField::Path->label(), 'max' => self::MAX_CATEGORY_NAME]), $part);
                }
            }
        }

        $out['path'] = $parts;

        foreach (['description', 'photo'] as $key) {
            if (array_key_exists($key, $values)) {
                $out[$key] = $this->text($values[$key]);
            }
        }

        foreach (['meta_title' => CategorySheetField::MetaTitle, 'meta_description' => CategorySheetField::MetaDescription] as $key => $field) {
            if (array_key_exists($key, $values)) {
                $text = $this->text($values[$key]);

                if ($text !== null && mb_strlen($text) > self::MAX_META) {
                    $error($field, __('import.errors.too_long', ['field' => $field->label(), 'max' => self::MAX_META]), $text);
                } else {
                    $out[$key] = $text;
                }
            }
        }

        if (array_key_exists('sort', $values)) {
            try {
                $out['sort'] = $this->parser->integer($values['sort']);
            } catch (ValueParseException $e) {
                $error(CategorySheetField::Sort, $e->getMessage(), $values['sort']);
            }
        }

        if (array_key_exists('active', $values)) {
            try {
                $out['active'] = $this->parser->bool($values['active']);
            } catch (ValueParseException $e) {
                $error(CategorySheetField::Active, $e->getMessage(), $values['active']);
            }
        }

        if (array_key_exists('sales_mode', $values)) {
            try {
                $parsed = $this->parser->salesMode($values['sales_mode']);
                $out['sales_mode'] = $parsed instanceof SalesMode ? $parsed->value : $parsed;
            } catch (ValueParseException $e) {
                $error(CategorySheetField::SalesMode, $e->getMessage(), $values['sales_mode']);
            }
        }

        if (array_key_exists('age', $values)) {
            try {
                $out['age'] = $this->parser->age($values['age']);
            } catch (ValueParseException $e) {
                $error(CategorySheetField::Age, $e->getMessage(), $values['age']);
            }
        }

        return ['errors' => $errors, 'values' => $out];
    }

    /**
     * @param  list<RowIssue>  $errors
     */
    private function action(array $errors, bool $productExists, ImportMode $mode): string
    {
        if ($errors !== []) {
            return RowValidationResult::ACTION_ERROR;
        }

        if ($productExists) {
            return RowValidationResult::ACTION_UPDATE;
        }

        return $mode === ImportMode::PricesStock ? RowValidationResult::ACTION_SKIP : RowValidationResult::ACTION_CREATE;
    }

    /**
     * Parse a mapped field with the given parser; on success store the value, on failure add an error.
     *
     * @param  callable(?string): mixed  $parse
     * @param  array<string, mixed>  $values
     * @param  list<RowIssue>  $errors
     */
    private function parsed(MappedRow $row, ImportField $field, callable $parse, array &$values, array &$errors): mixed
    {
        if (! $row->has($field->value)) {
            return null;
        }

        try {
            $value = $parse($row->get($field->value));
        } catch (ValueParseException $e) {
            $errors[] = new RowIssue($field->value, $field->label(), $e->getMessage(), $row->get($field->value));

            return null;
        }

        $values[$field->value] = $value;

        return $value;
    }

    /**
     * WD-06: `weight_g` = grams or false (erase), `dimensions` = [length, width, height] in millimetres or false. A blank
     * cell leaves the key out, so nothing changes whatever the empty-cell policy says.
     *
     * @param  array<string, mixed>  $values
     * @param  list<RowIssue>  $errors
     */
    private function measures(MappedRow $row, array &$values, array &$errors): void
    {
        $error = function (ImportField $field, string $key, ?string $value) use (&$errors): void {
            $errors[] = new RowIssue($field->value, $field->label(), __($key), $value);
        };

        $weight = $this->text($row->get(ImportField::Weight->value));

        if ($weight !== null) {
            try {
                $values['weight_g'] = $this->erases($weight) ? false : $this->grams($weight);
            } catch (InvalidArgumentException) {
                $error(ImportField::Weight, 'delivery.errors.weight_value', $weight);
            }
        }

        $sides = [];

        foreach ([ImportField::Length, ImportField::Width, ImportField::Height] as $field) {
            $cell = $this->text($row->get($field->value));

            if ($cell === null) {
                continue;
            }

            try {
                $sides[$field->value] = $this->erases($cell) ? false : Measure::mmFromCm($cell);
            } catch (InvalidArgumentException) {
                $error($field, 'delivery.errors.side_value', $cell);

                return;
            }
        }

        $separate = null;

        if ($sides !== []) {
            $erased = count(array_filter($sides, fn (int|false $side): bool => $side === false));

            if (count($sides) !== 3 || ($erased !== 0 && $erased !== 3)) {
                $error(ImportField::Length, 'delivery.errors.three_sides', null);

                return;
            }

            $separate = $erased === 3 ? false : array_values($sides);
        }

        $combined = null;
        $cell = $this->text($row->get(ImportField::Dimensions->value));

        if ($cell !== null) {
            try {
                $combined = $this->erases($cell) ? false : $this->box($cell);
            } catch (InvalidArgumentException) {
                $error(ImportField::Dimensions, 'delivery.errors.box_value', $cell);

                return;
            }
        }

        if ($separate !== null && $combined !== null && $separate !== $combined) {
            $error(ImportField::Dimensions, 'delivery.errors.box_conflict', $cell);

            return;
        }

        if (($separate ?? $combined) !== null) {
            $values['dimensions'] = $separate ?? $combined;
        }
    }

    private function erases(string $value): bool
    {
        return in_array(mb_strtolower($value), ['нет', '-', '—'], true);
    }

    /** «0,25» is kilograms, «250 г» grams. */
    private function grams(string $value): int
    {
        if (preg_match('/^(\d[\d \x{00A0}]*)\s*(?:г|гр|g)\.?$/iu', $value, $match) === 1) {
            $grams = (int) preg_replace('/\D/', '', $match[1]);

            return $grams >= 1 && $grams <= Measure::MAX_WEIGHT_G ? $grams : throw new InvalidArgumentException('Weight out of range.');
        }

        return Measure::gramsFromKg((string) preg_replace('/\s*(?:кг|kg)\.?$/iu', '', $value));
    }

    /**
     * «30x20x5» in centimetres; «x», «х», «*», «×».
     *
     * @return list<int>
     */
    private function box(string $value): array
    {
        $parts = preg_split('/\s*[xх*×]\s*/iu', trim($value)) ?: [];

        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Not three sides.');
        }

        return array_map(Measure::mmFromCm(...), $parts);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<RowIssue>  $errors
     */
    private function stringField(MappedRow $row, ImportField $field, int $max, array &$values, array &$errors): void
    {
        if (! $row->has($field->value)) {
            return;
        }

        $text = $this->text($row->get($field->value));

        if ($text !== null && mb_strlen($text) > $max) {
            $errors[] = new RowIssue($field->value, $field->label(), __('import.errors.too_long', ['field' => $field->label(), 'max' => $max]), $text);

            return;
        }

        $values[$field->value] = $text;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<RowIssue>  $errors
     */
    private function category(MappedRow $row, string $separator, array &$values, array &$errors): void
    {
        if (! $row->has('category')) {
            return;
        }

        $field = ImportField::Category;
        $parts = $this->parser->categoryPath($row->get('category'), $separator);

        if (count($parts) > Category::MAX_DEPTH) {
            $errors[] = new RowIssue($field->value, $field->label(), __('import.errors.category_too_deep', ['max' => Category::MAX_DEPTH]), $row->get('category'));

            return;
        }

        foreach ($parts as $part) {
            if (mb_strlen($part) > self::MAX_CATEGORY_NAME) {
                $errors[] = new RowIssue($field->value, $field->label(), __('import.errors.too_long', ['field' => $field->label(), 'max' => self::MAX_CATEGORY_NAME]), $part);

                return;
            }
        }

        $values['category'] = $parts;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<RowIssue>  $errors
     */
    private function photos(MappedRow $row, array &$values, array &$errors): void
    {
        if (! $row->has('photos')) {
            return;
        }

        $field = ImportField::Photos;
        $photos = $this->parser->photos($row->get('photos'));

        foreach ($photos as $photo) {
            if (mb_strlen($photo) > self::MAX_PHOTO) {
                $errors[] = new RowIssue($field->value, $field->label(), __('import.errors.photo_too_long', ['max' => self::MAX_PHOTO]), mb_substr($photo, 0, 100));

                return;
            }
        }

        $values['photos'] = $photos;
    }

    /**
     * Group price cells (GP-15): `values['group_prices']` is a list of `{code, qty, op: keep|delete|set, price?}`; a blank
     * cell is `keep` (the importer decides by the empty-cell policy), «-» is `delete`, an amount is `set` (kopecks, > 0).
     * Prices of one group must not grow with the quantity (GP-14); what depends on the stored rows is checked on apply.
     *
     * @param  array<string, mixed>  $values
     * @param  list<RowIssue>  $errors
     */
    private function groupPrices(MappedRow $row, array &$values, array &$errors): void
    {
        if ($row->groupPrices === []) {
            return;
        }

        $cells = [];
        /** @var array<string, array<int, array{price: int, key: string, raw: string}>> $sets */
        $sets = [];

        foreach ($row->groupPrices as $cell) {
            $label = ColumnMapper::fieldLabel($cell['key']);
            $list = ($cell['list'] ?? false) === true;
            $entry = ['code' => $cell['code'], 'qty' => $cell['qty']] + ($list ? ['list' => true] : []);

            if ($cell['value'] === null) {
                $cells[] = $entry + ['op' => 'keep'];

                continue;
            }

            if ($cell['value'] === __('admin_group_prices.import.delete_marker')) {
                $cells[] = $entry + ['op' => 'delete'];

                continue;
            }

            try {
                $price = $this->parser->price($cell['value']);
            } catch (ValueParseException $e) {
                $errors[] = new RowIssue($cell['key'], $label, $e->getMessage(), $cell['value']);

                continue;
            }

            if ($price === null || $price <= 0) {
                $errors[] = new RowIssue($cell['key'], $label, __('admin_group_prices.import.price_zero'), $cell['value']);

                continue;
            }

            $cells[] = $entry + ['op' => 'set', 'price' => $price];
            // GP-14 is a rule of group tiers; the rows of a price list are what the contract says (CP-02).
            if (! $list) {
                $sets[$cell['code']][$cell['qty']] = ['price' => $price, 'key' => $cell['key'], 'raw' => $cell['value']];
            }
        }

        foreach ($sets as $byQty) {
            ksort($byQty);
            $previous = null;

            foreach ($byQty as $qty => $set) {
                if ($previous !== null && $set['price'] > $previous['price']) {
                    $errors[] = new RowIssue($set['key'], ColumnMapper::fieldLabel($set['key']), __('pricing.tiers.errors.price_grows', [
                        'qty' => $qty,
                        'price' => Money::format($set['price']),
                        'previous_qty' => $previous['qty'],
                        'previous_price' => Money::format($previous['price']),
                    ]), $set['raw']);
                }

                $previous = ['qty' => $qty, 'price' => $set['price']];
            }
        }

        $values['group_prices'] = $cells;
    }

    /**
     * @param  list<ImportField>  $fields
     */
    private function hasAny(MappedRow $row, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($this->text($row->get($field->value)) !== null) {
                return true;
            }
        }

        return false;
    }

    private function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
