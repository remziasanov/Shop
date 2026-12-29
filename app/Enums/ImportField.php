<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Bundles\BundleFeatures;
use App\Services\Delivery\DeliveryFeatures;
use App\Settings\WarehouseSettings;

/**
 * Canonical product import columns (TZ appendix A). The backing value is the field key stored in
 * `imports.mapping` and used as the key of normalized staged rows.
 */
enum ImportField: string
{
    case Sku = 'sku';
    case Name = 'name';
    case Category = 'category';
    case Price = 'price';
    case CostPrice = 'cost_price';
    case OldPrice = 'old_price';
    case Stock = 'stock';
    case Unit = 'unit';
    case Brand = 'brand';
    case ShortDescription = 'short_description';
    case Description = 'description';
    case Photos = 'photos';
    case Active = 'active';
    case Featured = 'featured';
    case New = 'new';
    case SalesMode = 'sales_mode';
    case PriceOnRequest = 'price_on_request';
    case Sort = 'sort';
    case MetaTitle = 'meta_title';
    case MetaDescription = 'meta_description';
    case Age = 'age';
    case ParentSku = 'parent_sku';
    case Barcode = 'barcode';
    /** LS-07: read always; in the template and the catalog export only while the thresholds are on. */
    case LowStock = 'low_stock';
    /** WD-06: kilograms (or grams with «г»). Known only while weight and dimensions are on. */
    case Weight = 'weight';
    case Length = 'length';
    case Width = 'width';
    case Height = 'height';
    /** WD-06: «30x20x5» instead of the three columns; import only. */
    case Dimensions = 'dimensions';
    /** BN-52: «АРТИКУЛ×2; АРТИКУЛ2». Both exist only while bundles are on. */
    case Composition = 'composition';
    case BundleDiscount = 'bundle_discount';

    /** Prefix of mapping values that denote a characteristic column: "attr:Цвет". */
    public const ATTRIBUTE_PREFIX = 'attr:';

    /** Prefix of mapping values that denote an option column of variants: "opt:Цвет" (VR-16). */
    public const OPTION_PREFIX = 'opt:';

    /** Prefix of mapping values that denote a group price column: "gp:opt" (exact price) or "gp:opt:10" (tier from 10 pcs), GP-15. */
    public const GROUP_PRICE_PREFIX = 'gp:';

    /** CP-11: mapping targets of the prices of contract price lists. */
    public const PRICE_LIST_PREFIX = 'pl:';

    public function label(): string
    {
        return __('import.fields.'.$this->value);
    }

    /**
     * Header synonyms from TZ appendix A (raw text; compare through HeaderNormalizer).
     * The Russian label and the key itself are always accepted as well.
     *
     * @return list<string>
     */
    public function synonyms(): array
    {
        $own = match ($this) {
            self::Sku => ['sku', 'код', 'код товара', 'артикул товара'],
            self::Name => ['наименование', 'name', 'товар'],
            self::Category => ['раздел', 'путь категории', 'category'],
            self::Price => ['базовая цена', 'розничная цена', 'price'],
            self::CostPrice => ['закупка', 'себестоимость', 'cost'],
            self::OldPrice => ['цена до скидки', 'old price'],
            self::Stock => ['количество', 'кол-во', 'наличие', 'stock', 'qty'],
            self::Unit => ['ед.', 'ед. изм.', 'unit'],
            self::Brand => ['производитель', 'марка', 'brand'],
            self::ShortDescription => ['анонс', 'short description'],
            self::Description => ['полное описание', 'description'],
            self::Photos => ['изображения', 'картинки', 'photo', 'images'],
            self::Active => ['показывать', 'опубликован', 'active'],
            self::Featured => ['хит продаж', 'featured'],
            self::New => ['new'],
            self::SalesMode => ['режим', 'sales mode'],
            self::PriceOnRequest => ['price on request'],
            self::Sort => ['сортировка', 'sort'],
            self::MetaTitle => ['seo title'],
            self::MetaDescription => ['seo description'],
            self::Age => ['возрастное ограничение', 'age'],
            self::ParentSku => ['родительский артикул', 'parent sku', 'карточка'],
            self::Barcode => ['barcode', 'ean', 'gtin'],
            self::LowStock => ['порог', 'мало на складе', 'low stock', 'reorder point'],
            self::Weight => ['вес кг', 'масса', 'weight'],
            self::Length => ['length'],
            self::Width => ['width'],
            self::Height => ['height'],
            self::Dimensions => ['размеры упаковки', 'ДхШхВ', 'dimensions'],
            // Never a bare «состав» (ingredients) or «комплект» (the contents of the box).
            self::Composition => ['комплект: состав', 'bundle'],
            self::BundleDiscount => ['скидка набора', 'bundle discount'],
        };

        // The key «composition» is no header either: it reads as «ingredients» too.
        return [...$own, $this->label(), ...($this === self::Composition ? [] : [$this->value])];
    }

    /**
     * Fields that only belong to a variant row (VR-16).
     */
    public function isVariantOnly(): bool
    {
        return in_array($this, [self::ParentSku, self::Barcode], true);
    }

    /**
     * Fields that make sense in "prices and stock only" mode (besides the SKU).
     */
    public function isPriceOrStock(): bool
    {
        return in_array($this, [self::Price, self::CostPrice, self::OldPrice, self::Stock], true);
    }

    /**
     * The columns of the import template and of the catalog export (LS-07): «Порог остатка» only while the thresholds
     * are on, so the files of other shops do not change.
     *
     * @return list<self>
     */
    public static function columns(): array
    {
        $enabled = app(WarehouseSettings::class)->low_stock_enabled;

        return collect(self::cases())
            ->filter(fn (self $field): bool => ($field !== self::LowStock || $enabled) && $field !== self::Dimensions && $field->isAvailable())
            ->values()->all();
    }

    /** WD-06: a weight or size column. */
    public function isMeasure(): bool
    {
        return in_array($this, [self::Weight, self::Length, self::Width, self::Height, self::Dimensions], true);
    }

    /**
     * WD-01, BN-52: weight, size and bundle columns exist only while their feature is on; otherwise they are «не
     * используется».
     */
    public function isAvailable(): bool
    {
        return match (true) {
            $this->isMeasure() => app(DeliveryFeatures::class)->dimensions(),
            $this === self::Composition, $this === self::BundleDiscount => app(BundleFeatures::class)->enabled(),
            default => true,
        };
    }

    /**
     * @return array<string, string> field key => Russian label, for mapping selects
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            if ($case->isAvailable()) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }

    /**
     * Mapping value of a characteristic column.
     */
    public static function attributeKey(string $name): string
    {
        return self::ATTRIBUTE_PREFIX.$name;
    }

    /**
     * Characteristic name of a mapping value ("attr:Цвет" => "Цвет"), null for plain fields.
     */
    public static function attributeName(?string $mappingValue): ?string
    {
        if ($mappingValue === null || ! str_starts_with($mappingValue, self::ATTRIBUTE_PREFIX)) {
            return null;
        }

        $name = substr($mappingValue, strlen(self::ATTRIBUTE_PREFIX));

        return $name === '' ? null : $name;
    }

    /**
     * Mapping value of an option column.
     */
    public static function optionKey(string $name): string
    {
        return self::OPTION_PREFIX.$name;
    }

    /**
     * Option name of a mapping value ("opt:Цвет" => "Цвет"), null for everything else.
     */
    public static function optionName(?string $mappingValue): ?string
    {
        if ($mappingValue === null || ! str_starts_with($mappingValue, self::OPTION_PREFIX)) {
            return null;
        }

        $name = substr($mappingValue, strlen(self::OPTION_PREFIX));

        return $name === '' ? null : $name;
    }

    /**
     * Mapping value of a group price column: `gp:<code>` for the exact price (`$qty` 1 or null), `gp:<code>:<N>` for a tier.
     * The code is lower-cased: group codes are compared without regard to case.
     */
    public static function groupPriceKey(string $code, ?int $qty = null): string
    {
        $key = self::GROUP_PRICE_PREFIX.mb_strtolower($code, 'UTF-8');

        return $qty === null || $qty <= 1 ? $key : $key.':'.$qty;
    }

    /**
     * Group code and minimum quantity (1 = the exact price) of a mapping value, null for everything else.
     *
     * @return array{code: string, qty: int}|null
     */
    public static function groupPriceTarget(?string $mappingValue): ?array
    {
        if ($mappingValue === null || preg_match('/^gp:([a-z0-9][a-z0-9-]*)(?::(\d{1,9}))?$/', $mappingValue, $match) !== 1) {
            return null;
        }

        $qty = isset($match[2]) ? (int) $match[2] : 1;

        return $qty >= 1 ? ['code' => $match[1], 'qty' => $qty] : null;
    }

    /**
     * CP-11: mapping value of a price list column: `pl:<code>` (from one piece) or `pl:<code>:<N>`, the code lower-cased.
     */
    public static function priceListKey(string $code, ?int $qty = null): string
    {
        $key = self::PRICE_LIST_PREFIX.mb_strtolower($code, 'UTF-8');

        return $qty === null || $qty <= 1 ? $key : $key.':'.$qty;
    }

    /**
     * @return array{code: string, qty: int}|null
     */
    public static function priceListTarget(?string $mappingValue): ?array
    {
        if ($mappingValue === null || preg_match('/^pl:([a-z0-9][a-z0-9_-]{0,63})(?::(\d{1,9}))?$/', $mappingValue, $match) !== 1) {
            return null;
        }

        $qty = isset($match[2]) ? (int) $match[2] : 1;

        return $qty >= 1 ? ['code' => $match[1], 'qty' => $qty] : null;
    }

    /**
     * A price column of either kind: a customer group or a price list (`list`).
     *
     * @return array{code: string, qty: int, list: bool}|null
     */
    public static function priceColumnTarget(?string $mappingValue): ?array
    {
        $group = self::groupPriceTarget($mappingValue);

        if ($group !== null) {
            return $group + ['list' => false];
        }

        $list = self::priceListTarget($mappingValue);

        return $list === null ? null : $list + ['list' => true];
    }
}
