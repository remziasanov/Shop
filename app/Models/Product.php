<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AgeRestriction;
use App\Enums\BundleIssue;
use App\Enums\BundlePriceMode;
use App\Enums\ProductKind;
use App\Enums\SalesMode;
use App\Observers\ProductObserver;
use App\Services\Access\AccessSet;
use App\Services\Access\ViewerContext;
use App\Services\Bundles\BundleFeatures;
use App\Services\Catalog\CategoryTree;
use App\Services\Content\HtmlSanitizer;
use App\Services\Pricing\Priceable;
use App\Services\Search\SearchExpander;
use App\Services\Search\SearchNormalizer;
use App\Services\Search\VariantSearch;
use App\Services\Stock\Stockable;
use App\Support\Money;
use Carbon\CarbonInterface;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Catalog product.
 *
 * Money columns are decimal(12,2) and are cast to strings ("1290.00"); do arithmetic through
 * {@see Money} (kopecks), never floats. `final_price`, `display_old_price`, `price_calculated_at`,
 * `slug` (when empty) and `search_text` are maintained by the observer and not mass assignable.
 *
 * Note: the TZ column is named `attributes` (list of {name, value}). Eloquent keeps its own raw
 * `$attributes` property, so access it as `$product->getAttribute('attributes')` or via {@see specs()}.
 *
 * @property int $id
 * @property int $category_id
 * @property string $sku
 * @property string $name
 * @property string $slug
 * @property string|null $brand
 * @property string|null $short_description
 * @property string|null $description
 * @property string $base_price
 * @property string|null $cost_price
 * @property string|null $compare_at_price
 * @property string|null $fixed_price
 * @property bool $price_on_request
 * @property string $final_price with variants: the minimum over the active variants (VR-07)
 * @property string|null $final_price_max with variants: the maximum over the active variants; null without variants
 * @property bool $has_variants the card works with variants (VR-02); toggled by VariantService only
 * @property string|null $display_old_price
 * @property CarbonInterface|null $price_calculated_at
 * @property int $reviews_count RV-15: published reviews (written by ReviewRatings only)
 * @property int $rating_sum RV-15: sum of their ratings
 * @property int|null $stock_qty with variants: an aggregate over the active variants (VR-06)
 * @property int $reserved_qty with variants: an aggregate over the active variants (VR-06)
 * @property int|null $weight_g WD-02: grams; null = inherited
 * @property int|null $length_mm WD-02: millimetres
 * @property int|null $width_mm
 * @property int|null $height_mm
 * @property int|null $low_stock_threshold LS-02: own «low stock» threshold; null = the shop-wide one, 0 = do not watch
 * @property string $unit
 * @property ProductKind $kind BN-02: set at creation, never changed
 * @property BundlePriceMode|null $bundle_price_mode
 * @property string|null $bundle_discount percent or rubles, by the mode
 * @property string|null $bundle_parts_price BN-18: retail sum of the parts
 * @property int $bundle_version BN-05: grows with every change of the composition
 * @property BundleIssue|null $bundle_issue BN-06 (a cache; decisions use BundleAvailability)
 * @property bool $bundle_has_choice BN-57: a row of the composition lets the buyer choose (written by BundleEditor only)
 * @property SalesMode|null $sales_mode
 * @property AgeRestriction|null $age_restriction own level only; the effective one comes from AgeRestrictionResolver
 * @property bool $is_active
 * @property bool $is_featured
 * @property bool $is_new
 * @property string $search_text
 * @property int $sort_order
 * @property string|null $meta_title
 * @property string|null $meta_description
 * @property-read Category $category
 * @property-read Collection<int, ProductImage> $images
 * @property-read ProductImage|null $mainImage
 * @property-read Collection<int, ProductAttributeValue> $attributeValues
 * @property-read Collection<int, ProductVariant> $variants
 * @property-read Collection<int, Review> $reviews
 * @property-read Collection<int, OptionType> $options axes of the card in order
 */
#[ObservedBy(ProductObserver::class)]
class Product extends Model implements Priceable, Stockable
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    /** New products work without variants (VR-02); written through VariantService. */
    protected $attributes = ['has_variants' => false, 'reviews_count' => 0, 'rating_sum' => 0, 'kind' => 'simple', 'bundle_version' => 0];

    protected $fillable = [
        'category_id',
        'sku',
        'name',
        'slug',
        'brand',
        'short_description',
        'description',
        'attributes',
        'base_price',
        'cost_price',
        'compare_at_price',
        'fixed_price',
        'price_on_request',
        'low_stock_threshold',
        'weight_g',
        'length_mm',
        'width_mm',
        'height_mm',
        'unit',
        'sales_mode',
        'age_restriction',
        'is_active',
        'is_featured',
        'is_new',
        'sort_order',
        'meta_title',
        'meta_description',
        // BN-02: only a new card takes it (the observer refuses a change).
        'kind',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'kind' => ProductKind::class,
            'bundle_price_mode' => BundlePriceMode::class,
            'bundle_discount' => 'decimal:2',
            'bundle_parts_price' => 'decimal:2',
            'bundle_version' => 'integer',
            'bundle_issue' => BundleIssue::class,
            'bundle_has_choice' => 'boolean',
            'base_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'fixed_price' => 'decimal:2',
            'final_price' => 'decimal:2',
            'final_price_max' => 'decimal:2',
            'has_variants' => 'boolean',
            'display_old_price' => 'decimal:2',
            'price_on_request' => 'boolean',
            'price_calculated_at' => 'datetime',
            'stock_qty' => 'integer',
            'low_stock_threshold' => 'integer',
            'weight_g' => 'integer',
            'length_mm' => 'integer',
            'width_mm' => 'integer',
            'height_mm' => 'integer',
            'reserved_qty' => 'integer',
            'reviews_count' => 'integer',
            'rating_sum' => 'integer',
            'sales_mode' => SalesMode::class,
            'age_restriction' => AgeRestriction::class,
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'is_new' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * All photos in display order (first = main).
     *
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The main photo (lowest sort_order); eager-loadable without loading every image.
     *
     * @return HasOne<ProductImage, $this>
     */
    public function mainImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->ofMany(['sort_order' => 'min', 'id' => 'min']);
    }

    /**
     * RV-31: every review of the card, whatever its status.
     *
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * Normalized characteristic values (FL-03); written only through AttributeService.
     *
     * @return HasMany<ProductAttributeValue, $this>
     */
    public function attributeValues(): HasMany
    {
        return $this->hasMany(ProductAttributeValue::class);
    }

    /**
     * Live variants in display order (VR-03).
     *
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Axes of the card: option types in axis order (VR-02).
     *
     * @return BelongsToMany<OptionType, $this>
     */
    public function options(): BelongsToMany
    {
        return $this->belongsToMany(OptionType::class, 'product_options')
            ->withPivot('sort_order')
            ->orderBy('product_options.sort_order');
    }

    /**
     * Favorites rows of signed-in customers (WL-02, WL-10).
     *
     * @return HasMany<WishlistItem, $this>
     */
    public function wishlistItems(): HasMany
    {
        return $this->hasMany(WishlistItem::class);
    }

    /**
     * Manual links of the card to other products in their order (RL-02).
     *
     * @return HasMany<ProductRelation, $this>
     */
    public function productRelations(): HasMany
    {
        return $this->hasMany(ProductRelation::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * «Back in stock» requests of the card and its variants (BS-04).
     *
     * @return HasMany<StockSubscription, $this>
     */
    public function stockSubscriptions(): HasMany
    {
        return $this->hasMany(StockSubscription::class);
    }

    /**
     * SJ-12: the stock journal of the card and of its variants.
     *
     * @return HasMany<StockMovement, $this>
     */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function isBundle(): bool
    {
        return $this->kind === ProductKind::Bundle;
    }

    /**
     * BN-03: the composition of a bundle in its order.
     *
     * @return HasMany<BundleItem, $this>
     */
    public function bundleItems(): HasMany
    {
        return $this->hasMany(BundleItem::class, 'bundle_id')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Products visible on the storefront: the product is active and so is its category together with
     * all ancestors (SF-16). Uses the cached category tree, no extra query.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_active'), true)
            ->whereIn($query->qualifyColumn('category_id'), app(CategoryTree::class)->visibleCategoryIds());

        // BN-01: with bundles off the existing ones behave like switched-off products.
        if (app(BundleFeatures::class)->hidesBundles()) {
            $query->where($query->qualifyColumn('kind'), '!=', ProductKind::Bundle->value);
        }
    }

    /**
     * Products the current storefront viewer may see: active ones in the categories of the viewer's customer group
     * (CG-13). Use it for every storefront query; admin and console code uses {@see scopeActive()} or no scope.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeStorefront(Builder $query): void
    {
        $query->visibleTo(app(ViewerContext::class)->access());
    }

    /**
     * The same rule as {@see scopeStorefront()} for an already resolved access set (no viewer lookup).
     *
     * @param  Builder<Product>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessSet $access): void
    {
        $query->active();
        $access->applyToProducts($query, $query->qualifyColumn('category_id'));
    }

    /**
     * Search by name / SKU / brand (D-019): every word must occur in `search_text`; an exact SKU match
     * is ordered first. The exact article or barcode of an active variant matches too and comes before all (VR-21). Adds an ORDER BY, so apply it before other orderings when relevance matters.
     * With `$synonyms` (storefront search only, SR-03, SR-07) a word also matches its synonyms.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeSearch(Builder $query, string $term, bool $synonyms = false): void
    {
        $normalizer = app(SearchNormalizer::class);
        $variants = app(VariantSearch::class);
        $words = $normalizer->words($term);

        if ($words === []) {
            return;
        }

        $column = $query->qualifyColumn('search_text');
        $idColumn = $query->qualifyColumn('id');
        $exact = $variants->exactTerm($term);
        $expression = $synonyms
            ? app(SearchExpander::class)->expand($term)
            : ['words' => array_map(fn (string $word): array => [$word], $words), 'phrases' => []];
        $like = fn (Builder $where, string $text, string $boolean = 'and') => $where->whereRaw(
            "{$column} like ? escape '!'", ['%'.$normalizer->escapeLike($text).'%'], $boolean,
        );

        // VR-21: all words match the card's search text, OR the phrase is exactly the article / barcode of an active variant.
        $query->where(function (Builder $match) use ($expression, $like, $variants, $idColumn, $exact): void {
            $match->where(function (Builder $text) use ($expression, $like): void {
                $text->where(function (Builder $all) use ($expression, $like): void {
                    foreach ($expression['words'] as $alternatives) {
                        if (count($alternatives) === 1) {
                            $like($all, $alternatives[0]);

                            continue;
                        }

                        $all->where(function (Builder $any) use ($alternatives, $like): void {
                            foreach ($alternatives as $alternative) {
                                $like($any, $alternative, 'or');
                            }
                        });
                    }
                });

                foreach ($expression['phrases'] as $phrase) {
                    $like($text, $phrase, 'or');
                }
            });
            $match->orWhereExists(fn (QueryBuilder $exists) => $variants->constrain($exists, $idColumn, $exact));
        });

        // Cards found by a variant article come first, then those found by the card's own article.
        $query->orderByRaw(
            "case when exists (select 1 from product_variants pv where pv.product_id = {$idColumn} and pv.is_active = 1 and pv.deleted_at is null and (pv.sku = ? or pv.barcode = ?)) then 0 else 1 end",
            [$exact, $exact],
        );
        $query->orderByRaw("case when lower({$query->qualifyColumn('sku')}) = ? then 0 else 1 end", [$normalizer->normalize($term)]);
    }

    /**
     * Characteristics as a clean list of ['name' => string, 'value' => string] pairs.
     *
     * @return list<array{name: string, value: string}>
     */
    public function specs(): array
    {
        $raw = $this->getAttribute('attributes');
        $specs = [];

        if (! is_array($raw)) {
            return $specs;
        }

        foreach ($raw as $row) {
            if (is_array($row) && isset($row['name']) && (string) $row['name'] !== '') {
                $specs[] = ['name' => (string) $row['name'], 'value' => (string) ($row['value'] ?? '')];
            }
        }

        return $specs;
    }

    /**
     * Stock that can still be sold: stock_qty - reserved_qty, or null when stock is not tracked.
     * For a card with variants this is the aggregate; decisions about availability use the variant.
     */
    public function availableQty(): ?int
    {
        return $this->stock_qty === null ? null : $this->stock_qty - $this->reserved_qty;
    }

    public function stockProduct(): Product
    {
        return $this;
    }

    public function stockProductId(): int
    {
        return $this->id;
    }

    public function priceProductId(): int
    {
        return $this->id;
    }

    public function priceVariantId(): ?int
    {
        return null;
    }

    public function retailPriceKopecks(): int
    {
        return Money::fromRubles((string) $this->final_price);
    }

    public function retailOldPriceKopecks(): ?int
    {
        return $this->display_old_price !== null ? Money::fromRubles((string) $this->display_old_price) : null;
    }

    public function stockVariantId(): ?int
    {
        return null;
    }

    public function stockName(): string
    {
        return (string) $this->name;
    }

    /**
     * Discount in whole percent when an old price is shown, otherwise null.
     */
    public function discountPercent(): ?int
    {
        if ($this->display_old_price === null) {
            return null;
        }

        $old = Money::fromRubles($this->display_old_price);
        $final = Money::fromRubles($this->final_price);

        if ($old <= 0 || $final >= $old) {
            return null;
        }

        return (int) round(($old - $final) * 100 / $old);
    }

    /**
     * Full description sanitized for output (NF-10).
     */
    public function safeDescription(): string
    {
        return app(HtmlSanitizer::class)->sanitize($this->description);
    }
}
