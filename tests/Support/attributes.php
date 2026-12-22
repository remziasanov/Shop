<?php

declare(strict_types=1);

use App\Models\Attribute;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Services\Catalog\AttributeService;
use App\Services\Export\CatalogExporter;
use App\Services\Import\ImportReader;
use App\Settings\CatalogSettings;

/**
 * Helpers of the characteristic tests (stage 10).
 */
function attrService(): AttributeService
{
    return app(AttributeService::class);
}

function attrMigrated(): void
{
    $settings = app(CatalogSettings::class);
    $settings->attributes_migrated_at = now()->toIso8601String();
    $settings->save();
}

/**
 * Resets the flag: migrations set it on a fresh DB (nothing to migrate), the legacy JSON branches need it null.
 */
function attrNotMigrated(): void
{
    $settings = app(CatalogSettings::class);
    $settings->attributes_migrated_at = null;
    $settings->save();
}

function attrValuesOf(Product $product, Attribute $attribute): array
{
    return ProductAttributeValue::query()->where('product_id', $product->id)->where('attribute_id', $attribute->id)->get()->all();
}

/**
 * Gives a product list characteristics through the tables (the only state a migrated shop has): attribute name => value.
 * Missing list attributes are created.
 *
 * @param  array<string, string>  $values
 */
function attrGive(Product $product, array $values): void
{
    $items = [];

    foreach ($values as $name => $value) {
        $attribute = Attribute::query()->where('name', $name)->first() ?? attrService()->createAttribute(['name' => $name, 'type' => 'list', 'is_filterable' => true]);
        $items[] = ['attribute_id' => $attribute->id, 'values' => [$value]];
    }

    attrService()->setProductValues($product, $items, false);
}

/**
 * Header cells of the «Товары» sheet of an exported file.
 *
 * @return list<string>
 */
function attrExportHeaders(string $path): array
{
    foreach ((new ImportReader)->open($path, 'Товары') as $row) {
        return array_map('strval', $row);
    }

    return [];
}

/**
 * One cell of the «Товары» sheet of an exported file: the value of $header in the row of the product with the SKU.
 * Null for an empty cell or an unknown SKU.
 */
function attrExportCell(string $path, string $sku, string $header): ?string
{
    $headers = null;

    foreach ((new ImportReader)->open($path, 'Товары') as $row) {
        $row = array_map(fn ($cell): ?string => $cell === null ? null : (string) $cell, $row);

        if ($headers === null) {
            $headers = $row;

            continue;
        }

        $skuColumn = array_search('Артикул', $headers, true);
        $column = array_search($header, $headers, true);

        if ($skuColumn !== false && $column !== false && ($row[$skuColumn] ?? null) === $sku) {
            $cell = $row[$column] ?? null;

            return $cell === '' ? null : $cell;
        }
    }

    return null;
}

/**
 * Header of a characteristic column in the export and the import template («Х: Материал»).
 */
function attrHeader(string $name): string
{
    return CatalogExporter::attributeHeader($name);
}
