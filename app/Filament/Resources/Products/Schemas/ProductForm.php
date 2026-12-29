<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Schemas;

use App\Enums\AgeRestriction;
use App\Enums\AttributeType;
use App\Enums\BundlePriceMode;
use App\Enums\DiscountRuleType;
use App\Enums\SalesMode;
use App\Filament\Resources\DiscountRules\DiscountRuleResource;
use App\Filament\Resources\PriceHistory\PriceHistoryResource;
use App\Filament\Resources\Products\Support\BundleFields;
use App\Filament\Resources\Products\Support\GroupPricesEditor;
use App\Filament\Resources\Products\Support\PhotoUpload;
use App\Filament\Resources\Products\Support\RelatedProductsEditor;
use App\Filament\Support\MeasureFields;
use App\Models\DiscountRule;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Rules\RublesAmount;
use App\Services\Age\AgeHint;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\B2b\PriceLists\ContractPriceExplanation;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleGuard;
use App\Services\Catalog\AttributeService;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\ProductAttributeEditor;
use App\Services\Delivery\ItemMeasures;
use App\Services\Delivery\Measure;
use App\Services\Discounts\DiscountRuleData;
use App\Services\Discounts\DiscountRuleRepository;
use App\Services\Discounts\TogetherFeature;
use App\Services\Pricing\PriceResult;
use App\Services\Pricing\ProductPriceUpdater;
use App\Services\Sales\SalesModeResolver;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\LowStockThreshold;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Livewire\Component as LivewireComponent;

/**
 * Product form with tabs (TZ 6.6).
 *
 * Characteristics (FL-03): the typed editor `typed_specs` saved by the pages through ProductAttributeEditor; the legacy
 * repeater `specs` (mapped to the JSON column) only for products that were not migrated yet.
 */
final class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('product')
                ->columnSpanFull()
                ->persistTabInQueryString()
                ->tabs([
                    self::mainTab(),
                    self::priceTab(),
                    self::groupPricesTab(),
                    BundleFields::tab(),
                    self::stockTab(),
                    self::variantsTab(),
                    self::salesTab(),
                    self::descriptionTab(),
                    self::attributesTab(),
                    self::photosTab(),
                    self::relatedTab(),
                    self::seoTab(),
                ]),
        ]);
    }

    private static function mainTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.main'))
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('name')
                        ->label(__('admin_products.fields.name'))
                        ->required()
                        ->maxLength(500),
                    // Unique among all rows, trashed ones included (the DB index does not ignore them).
                    TextInput::make('sku')
                        ->label(__('admin_products.fields.sku'))
                        ->required()
                        ->maxLength(100)
                        ->unique(table: 'products', column: 'sku', ignoreRecord: true),
                    TextInput::make('slug')
                        ->label(__('admin_products.fields.slug'))
                        ->helperText(__('admin_products.fields.slug_hint'))
                        ->maxLength(255),
                    Select::make('category_id')
                        ->label(__('admin_products.fields.category'))
                        ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                        ->required()
                        ->searchable()
                        ->native(false)
                        ->live(),
                    // AG-12: the product can only set its own level; empty means inherit from the category.
                    Select::make('age_restriction')
                        ->label(__('age_gate.admin.field'))
                        ->placeholder(__('age_gate.admin.none'))
                        ->options(AgeRestriction::options())
                        ->native(false)
                        ->live()
                        ->helperText(fn (Get $get): string => AgeHint::text(
                            app(AgeRestrictionResolver::class)->describeFor(
                                AgeRestriction::tryFrom((string) $get('age_restriction')),
                                filled($get('category_id')) ? (int) $get('category_id') : null,
                            ),
                        )),
                    TextInput::make('brand')
                        ->label(__('admin_products.fields.brand'))
                        ->maxLength(255)
                        ->datalist(fn (): array => self::brands())
                        ->live(onBlur: true),
                    TextInput::make('sort_order')
                        ->label(__('admin_products.fields.sort_order'))
                        ->numeric()
                        ->integer()
                        ->minValue(-1_000_000)
                        ->maxValue(1_000_000)
                        ->default(0),
                    Toggle::make('is_active')
                        ->label(__('admin_products.fields.is_active'))
                        ->default(true)
                        ->helperText(fn (?Model $record): ?string => self::usedInBundles($record)),
                    Toggle::make('is_featured')
                        ->label(__('admin_products.fields.is_featured'))
                        ->default(false)
                        ->live(),
                    Toggle::make('is_new')
                        ->label(__('admin_products.fields.is_new'))
                        ->default(false)
                        ->live(),
                    // WL-10: how many signed-in customers keep the product in favorites; never who.
                    Text::make(fn (?Model $record): string => __('wishlist.admin.column').': '.($record instanceof Product ? $record->wishlistItems()->count() : 0))
                        ->tooltip(__('wishlist.admin.column_hint'))
                        ->visibleOn('edit'),
                ]),
            ]);
    }

    /** BN-07: «Входит в комплекты: …» under the activity switch of a component; one query, only with bundles on. */
    private static function usedInBundles(?Model $record): ?string
    {
        if (! $record instanceof Product || ! app(BundleFeatures::class)->enabled()) {
            return null;
        }

        $bundles = app(BundleGuard::class)->bundlesOfProducts([$record->id]);

        return $bundles === [] ? null : __('bundles.admin.used_in').': '.BundleGuard::text($bundles);
    }

    /** BN-19: the explanation line of a saved bundle. */
    private static function bundlePriceLine(?Model $record): string
    {
        if (! $record instanceof Product || $record->bundle_parts_price === null) {
            return __('bundles.admin.calculated_hint');
        }

        return implode(' ', app(ProductPriceUpdater::class)->explain($record)->explanation->toLines());
    }

    private static function priceTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.price'))
            ->schema([
                Grid::make(['default' => 1, 'lg' => 3])->schema([
                    Grid::make(2)->columnSpan(['lg' => 2])->schema([
                        // BN-18: in the calculated modes the price of a bundle is written from its composition.
                        self::moneyInput('base_price')->required()->default('0.00')
                            ->hidden(fn (?Model $record, LivewireComponent $livewire, Get $get): bool => BundleFields::isBundle($record, $livewire) && BundleFields::mode($get) !== BundlePriceMode::Fixed),
                        // BN-02, BN-19: a bundle has no purchase, old or fixed price of its own.
                        self::moneyInput('cost_price')->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                        self::moneyInput('compare_at_price')->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                        self::moneyInput('fixed_price')
                            ->helperText(__('admin_products.fields.fixed_price_hint'))
                            ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                        Toggle::make('price_on_request')
                            ->label(__('admin_products.fields.price_on_request'))
                            ->live()
                            ->default(false)
                            ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                    ]),
                    Grid::make(1)->columnSpan(['lg' => 1])->schema([
                        // BN-19: a bundle explains its price by its composition, price rules do not apply to it.
                        Text::make(fn (?Model $record): string => self::bundlePriceLine($record))
                            ->visible(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                        Section::make(__('admin_products.price.final_block'))
                            ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire))
                            ->schema([
                                Text::make(fn (Get $get, ?Model $record): string => self::finalPriceSummary($get, $record))->weight('bold'),
                                Text::make(fn (Get $get, ?Model $record): string => self::oldPriceSummary($get, $record)),
                                Text::make(fn (Get $get, ?Model $record): HtmlString => self::explanationLines($get, $record))->color('gray'),
                                // CP-08: «для покупателя»: the first step is the price of their contract price list.
                                Select::make('contract_preview_customer')
                                    ->label(__('b2b.price_lists.fields.preview_customer'))
                                    ->searchable()
                                    ->getSearchResultsUsing(fn (string $search): array => app(ContractPriceExplanation::class)->customers($search))
                                    ->getOptionLabelUsing(fn (mixed $value): ?string => app(ContractPriceExplanation::class)->customerLabel((int) $value))
                                    ->dehydrated(false)
                                    ->live()
                                    ->visible(fn (?Model $record): bool => $record instanceof Product && app(ContractPriceExplanation::class)->available()),
                                Text::make(fn (Get $get, ?Model $record): HtmlString => new HtmlString(implode('<br>', array_map('e', $record instanceof Product && filled($get('contract_preview_customer'))
                                    ? app(ContractPriceExplanation::class)->lines($record, (int) $get('contract_preview_customer'))
                                    : []))))
                                    ->visible(fn (?Model $record): bool => $record instanceof Product && app(ContractPriceExplanation::class)->available()),
                            ]),
                        Section::make(__('admin_pricing.history.heading'))
                            ->collapsible()
                            ->visibleOn('edit')
                            ->schema([
                                SchemaView::make('filament.pricing.history-list')
                                    ->viewData(fn (?Model $record): array => self::historyViewData($record)),
                            ]),
                    ]),
                ]),
            ]);
    }

    /**
     * «Связанные товары» (RL-03).
     */
    private static function relatedTab(): Tab
    {
        return Tab::make(__('related.admin.tab'))
            ->visible(fn (): bool => RelatedProductsEditor::allowed())
            ->schema([...RelatedProductsEditor::components(), self::togetherRules()]);
    }

    /** BT-08: «Участвует в правилах „Купите вместе“», from the cached rules (no queries of its own). */
    private static function togetherRules(): TextEntry
    {
        $rules = fn (?Product $record): array => $record === null || ! app(TogetherFeature::class)->enabled() || Gate::denies('viewAny', DiscountRule::class) ? []
            : array_values(array_filter(app(DiscountRuleRepository::class)->active(), fn (DiscountRuleData $rule): bool => $rule->type === DiscountRuleType::Together
                && ($rule->inScope((int) $record->id, $record->category_id, $record->brand) || $rule->isCompanion((int) $record->id))));

        return TextEntry::make('together_rules')
            ->label(__('discounts.together.in_rules'))
            ->state(fn (?Product $record): HtmlString => new HtmlString(implode(', ', array_map(
                fn (DiscountRuleData $rule): string => '<a class="underline" href="'.e(DiscountRuleResource::getUrl('view', ['record' => $rule->id])).'">'.e($rule->name()).'</a>',
                $rules($record),
            ))))
            ->visible(fn (?Product $record): bool => $rules($record) !== []);
    }

    /**
     * «Цены для групп» (GP-17): exact prices and quantity tiers per customer group. A card with variants has them on its
     * variants (VR-20): the tab then only explains where to set them.
     */
    private static function groupPricesTab(): Tab
    {
        return Tab::make(__('admin_group_prices.tab.title'))
            ->visibleOn('edit')
            ->schema(fn (?Model $record): array => $record instanceof Product && $record->has_variants
                ? [Text::make(__('admin_group_prices.tab.variants_notice'))]
                : GroupPricesEditor::components(fn (): ?Product => $record instanceof Product ? $record : null));
    }

    private static function stockTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.stock'))
            ->schema([
                Grid::make(2)->schema([
                    // VR-24: with variants the figure is the sum over them and cannot be edited here.
                    TextInput::make('stock_qty')
                        ->label(fn (?Model $record): string => self::hasVariants($record) ? __('admin_variants.stock.sum_label') : __('admin_products.fields.stock_qty'))
                        ->helperText(fn (?Model $record): string => self::hasVariants($record) ? __('admin_variants.stock.sum_hint') : __('admin_products.fields.stock_qty_hint'))
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->maxValue(2_000_000_000)
                        ->disabled(fn (?Model $record): bool => self::hasVariants($record))
                        // D-052: written by the page hooks via StockService::setStock() only when changed.
                        ->dehydrated(false)
                        ->live(onBlur: true)
                        // BN-10: a bundle has no stock of its own.
                        ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                    TextInput::make('unit')
                        ->label(__('admin_products.fields.unit'))
                        ->default('шт')
                        ->required()
                        ->maxLength(20),
                    // LS-02: hidden while the thresholds are off, so a saved value is kept.
                    TextInput::make('low_stock_threshold')
                        ->label(__('admin_products.fields.low_stock_threshold'))
                        ->helperText(fn (?Model $record): string => self::thresholdHint($record))
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->maxValue(1_000_000)
                        ->visible(fn (): bool => app(WarehouseSettings::class)->low_stock_enabled)
                        ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                    TextInput::make('reserved_qty')
                        ->label(__('admin_products.fields.reserved_qty'))
                        ->default(0)
                        ->disabled()
                        ->dehydrated(false)
                        ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire)),
                    Section::make(__('admin_products.fields.available_qty'))
                        ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire))
                        ->schema([
                            Text::make(function (Get $get): string {
                                $stock = $get('stock_qty');

                                if ($stock === null || $stock === '') {
                                    return __('admin_products.table.stock_untracked');
                                }

                                return (string) ((int) $stock - (int) ($get('reserved_qty') ?? 0));
                            }),
                        ]),
                ]),
                // WD-08: the packed unit, what goes into a parcel.
                Section::make(__('delivery.fields.section'))
                    ->description(__('delivery.fields.section_hint'))
                    ->visible(fn (): bool => MeasureFields::visible())
                    ->columns(['default' => 1, 'md' => 4])
                    ->schema([
                        MeasureFields::weight('weight_g')->helperText(fn (?Model $record): string => self::measureHint($record)),
                        ...MeasureFields::dimensions(),
                    ]),
            ]);
    }

    /** WD-03: «Сейчас используется: 250 г (из категории „Футболки“)». */
    private static function measureHint(?Model $record): string
    {
        $measure = app(ItemMeasures::class)->for($record instanceof Product ? $record : null);

        return __('delivery.fields.in_use.'.$measure->weightSource->value, [
            'weight' => Measure::formatWeight($measure->weightG),
            'category' => (string) $measure->weightCategory,
        ]);
    }

    /**
     * «Модификации» (VR-02, VR-24): the state of the switch and a pointer to the table; the switch itself («Включить /
     * Выключить модификации», «Изменить опции») is in the header of the page, the table is the «Модификации» tab below.
     */
    private static function variantsTab(): Tab
    {
        return Tab::make(__('admin_variants.tab.title'))
            ->visibleOn('edit')
            ->hidden(fn (?Model $record, LivewireComponent $livewire): bool => BundleFields::isBundle($record, $livewire))
            ->schema([
                Toggle::make('has_variants')
                    ->label(__('admin_variants.tab.has_variants'))
                    ->helperText(__('admin_variants.tab.has_variants_hint'))
                    ->disabled()
                    ->dehydrated(false),
                Text::make(fn (?Model $record): string => self::variantsSummary($record)),
            ]);
    }

    /** LS-02: the threshold that acts now and where it comes from. */
    private static function thresholdHint(?Model $record): string
    {
        [$value, $source] = app(LowStockThreshold::class)->resolve($record instanceof Product ? $record : new Product);

        return __('admin_products.fields.low_stock_threshold_hint', ['value' => $value, 'source' => __('admin_products.fields.low_stock_source.'.$source)]);
    }

    private static function hasVariants(?Model $record): bool
    {
        return $record instanceof Product && $record->has_variants;
    }

    private static function variantsSummary(?Model $record): string
    {
        if (! $record instanceof Product || ! $record->has_variants) {
            return __('admin_variants.tab.off');
        }

        $axes = $record->options()->pluck('option_types.name')->implode(', ');

        return __('admin_variants.tab.on', ['axes' => $axes, 'count' => $record->variants()->count()]);
    }

    private static function salesTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.sales'))
            ->schema([
                Select::make('sales_mode')
                    ->label(__('admin_products.fields.sales_mode'))
                    ->options(SalesMode::options())
                    ->placeholder(__('admin_products.fields.sales_mode_inherit'))
                    ->native(false)
                    ->live(),
                Text::make(function (Get $get): string {
                    $category = $get('category_id');
                    $mode = SalesMode::tryFrom((string) ($get('sales_mode') instanceof SalesMode ? $get('sales_mode')->value : $get('sales_mode')));

                    $resolved = app(SalesModeResolver::class)->resolveFor(
                        $mode,
                        filled($category) ? (int) $category : null,
                        (bool) $get('price_on_request'),
                    );

                    return __('admin_products.sales.effective', ['mode' => $resolved->label()]);
                }),
            ]);
    }

    private static function descriptionTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.description'))
            ->schema([
                Textarea::make('short_description')
                    ->label(__('admin_products.fields.short_description'))
                    ->maxLength(500)
                    ->rows(4),
                // No file attachments: the editor only offers the formatting the HtmlSanitizer keeps.
                RichEditor::make('description')
                    ->label(__('admin_products.fields.description'))
                    ->toolbarButtons([
                        ['bold', 'italic', 'underline', 'strike', 'link'],
                        ['h2', 'h3'],
                        ['blockquote', 'bulletList', 'orderedList'],
                        ['undo', 'redo'],
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Typed editor on the dictionary of characteristics (FL-03). A product that still has its characteristics only
     * as v1 JSON (the migration of FL-04 is not finished) keeps the legacy key/value editor, so that saving the form
     * never replaces the JSON with an empty set.
     */
    private static function attributesTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.attributes'))
            ->schema([
                Text::make(__('admin_attributes.product.legacy_notice'))
                    ->color('warning')
                    ->visible(fn (?Model $record): bool => self::isLegacy($record)),
                self::legacyRepeater()
                    ->visible(fn (?Model $record): bool => self::isLegacy($record)),
                self::typedRepeater()
                    ->hidden(fn (?Model $record): bool => self::isLegacy($record)),
            ]);
    }

    private static function isLegacy(?Model $record): bool
    {
        return $record instanceof Product && app(ProductAttributeEditor::class)->isLegacy($record);
    }

    /**
     * The v1 editor: a list of name/value pairs written to the JSON column as it is (state key `specs`).
     */
    private static function legacyRepeater(): Repeater
    {
        return Repeater::make('specs')
            ->label(__('admin_products.fields.attributes'))
            ->helperText(__('admin_products.fields.attributes_hint'))
            ->schema([
                TextInput::make('name')
                    ->label(__('admin_products.fields.attribute_name'))
                    ->required()
                    ->maxLength(255),
                TextInput::make('value')
                    ->label(__('admin_products.fields.attribute_value'))
                    ->maxLength(1000),
            ])
            ->columns(2)
            ->reorderable()
            ->defaultItems(0)
            ->addActionLabel(__('admin_products.fields.attribute_add'))
            ->itemLabel(fn (array $state): ?string => $state['name'] ?? null);
    }

    /**
     * «характеристика → значение(я)» (state key `typed_specs`): a dictionary search, then an input by the type of the
     * characteristic. Rows are saved by {@see ProductAttributeEditor}; their order is the dictionary order.
     */
    private static function typedRepeater(): Repeater
    {
        $editor = app(ProductAttributeEditor::class);

        return Repeater::make('typed_specs')
            ->label(__('admin_products.fields.attributes'))
            ->helperText(__('admin_attributes.product.hint'))
            ->schema([
                Select::make('attribute_id')
                    ->label(__('admin_attributes.product.attribute'))
                    ->options(fn (): array => $editor->attributeOptions())
                    ->getSearchResultsUsing(fn (string $search): array => $editor->attributeOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $editor->attributeLabel($value))
                    ->searchable()
                    ->native(false)
                    ->required()
                    ->live()
                    ->distinct()
                    ->createOptionForm(fn (): ?array => self::canCreateAttributes() ? [
                        TextInput::make('name')->label(__('admin_attributes.fields.name'))->required()->maxLength(150),
                        Select::make('type')->label(__('admin_attributes.fields.type'))->options(AttributeType::options())->default(AttributeType::List->value)->required()->native(false)->live(),
                        TextInput::make('unit')->label(__('admin_attributes.fields.unit'))->maxLength(20)->visible(fn (Get $get): bool => $get('type') === AttributeType::Number->value),
                    ] : null)
                    ->createOptionUsing(function (array $data): int {
                        abort_unless(self::canCreateAttributes(), 403);

                        return app(AttributeService::class)->createAttribute($data + ['is_filterable' => false])->id;
                    }),
                TagsInput::make('list')
                    ->label(__('admin_attributes.product.values'))
                    ->helperText(__('admin_attributes.product.values_hint'))
                    ->suggestions(fn (Get $get): array => $editor->valueSuggestions($get('attribute_id')))
                    ->visible(fn (Get $get): bool => $editor->typeOf($get('attribute_id')) === AttributeType::List),
                TextInput::make('number')
                    ->label(__('admin_attributes.product.number'))
                    ->inputMode('decimal')
                    ->maxLength(30)
                    ->suffix(fn (Get $get): ?string => $editor->unitOf($get('attribute_id')))
                    ->visible(fn (Get $get): bool => $editor->typeOf($get('attribute_id')) === AttributeType::Number),
                Toggle::make('boolean')
                    ->label(__('admin_attributes.product.boolean'))
                    ->default(true)
                    ->visible(fn (Get $get): bool => $editor->typeOf($get('attribute_id')) === AttributeType::Boolean),
            ])
            ->columns(2)
            ->reorderable(false)
            ->defaultItems(0)
            ->addActionLabel(__('admin_attributes.product.add'))
            ->itemLabel(fn (array $state): ?string => $editor->attributeLabel($state['attribute_id'] ?? null));
    }

    private static function canCreateAttributes(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(PermissionService::class)->allows($user, 'attributes.create');
    }

    private static function photosTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.photos'))
            ->schema([
                // Create: photos are uploaded with the form and processed right after the product is saved.
                PhotoUpload::make()
                    ->visibleOn('create'),
                // Edit: the "Фото" relation manager below the form manages the existing photos.
                Text::make(__('admin_products.photos.manage_below'))
                    ->visibleOn('edit'),
            ]);
    }

    private static function seoTab(): Tab
    {
        return Tab::make(__('admin_products.tabs.seo'))
            ->schema([
                TextInput::make('meta_title')
                    ->label(__('admin_products.fields.meta_title'))
                    ->maxLength(255)
                    ->live(onBlur: true),
                Textarea::make('meta_description')
                    ->label(__('admin_products.fields.meta_description'))
                    ->maxLength(255)
                    ->rows(3)
                    ->live(onBlur: true),
                Section::make(__('admin_products.seo.preview'))
                    ->schema([
                        Text::make(fn (Get $get): string => (string) (filled($get('meta_title')) ? $get('meta_title') : $get('name')))
                            ->weight('bold')
                            ->color('primary'),
                        Text::make(fn (Get $get): string => url('/product/'.(filled($get('slug')) ? $get('slug') : '…')))
                            ->color('success'),
                        Text::make(fn (Get $get): string => (string) (filled($get('meta_description')) ? $get('meta_description') : $get('short_description')))
                            ->color('gray'),
                    ]),
            ]);
    }

    /**
     * Rubles input stored as a "1290.50" string; invalid input fails validation, no floats involved.
     */
    private static function moneyInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->label(__('admin_products.fields.'.$name))
            ->rule(new RublesAmount)
            ->inputMode('decimal')
            ->maxLength(20)
            ->live(onBlur: true)
            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? Money::toRubles(Money::fromRubles($state)) : null);
    }

    private static function finalPriceSummary(Get $get, ?Model $record): string
    {
        if ($get('price_on_request')) {
            return __('admin_products.price.on_request');
        }

        $result = self::preview($get, $record);

        return $result === null
            ? __('admin_products.price.invalid')
            : __('admin_products.price.final', ['price' => Money::format($result->finalPrice)]);
    }

    private static function oldPriceSummary(Get $get, ?Model $record): string
    {
        $result = self::preview($get, $record);

        if ($result === null || $get('price_on_request')) {
            return '';
        }

        return $result->displayOldPrice === null
            ? __('admin_products.price.no_old')
            : __('admin_products.price.old', ['price' => Money::format($result->displayOldPrice)]);
    }

    /**
     * Calculation steps of the live price (PR-03): base, rules, rounding.
     */
    private static function explanationLines(Get $get, ?Model $record): HtmlString
    {
        $result = $get('price_on_request') ? null : self::preview($get, $record);

        if ($result === null) {
            return new HtmlString('');
        }

        $lines = $result->explanation->toLines();

        // A lone base step means that no rule touched the price.
        if (count($lines) <= 1) {
            return new HtmlString(e(__('admin_products.price.rules_none')));
        }

        return new HtmlString(implode('<br>', array_map('e', $lines)));
    }

    /**
     * The result for the current form state; the record id lets rules limited to specific products match.
     * Null when an input is not a valid amount.
     */
    private static function preview(Get $get, ?Model $record): ?PriceResult
    {
        $value = static fn (string $key): ?string => filled($get($key)) ? (string) $get($key) : null;

        try {
            return app(ProductPriceUpdater::class)->explainValues(
                $value('base_price'),
                $value('fixed_price'),
                $value('compare_at_price'),
                filled($get('category_id')) ? (int) $get('category_id') : null,
                $value('brand'),
                (bool) $get('is_featured'),
                (bool) $get('is_new'),
                $value('cost_price'),
                $record instanceof Product ? $record->id : null,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Last 10 price history rows of the product for the read-only block on the edit page.
     *
     * @return array{rows: list<array{date: string, field: string, change: string, source: string}>, url: ?string}
     */
    private static function historyViewData(?Model $record): array
    {
        if (! $record instanceof Product) {
            return ['rows' => [], 'url' => null];
        }

        $rows = PriceHistoryResource::visibleRows(PriceHistory::query())
            ->with('group:id,name')
            ->where('product_id', $record->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (PriceHistory $row): array => [
                'date' => $row->created_at?->format(AppServiceProvider::DATE_TIME_FORMAT) ?? '',
                'field' => PriceHistoryResource::fieldLabel($row->field).($row->group !== null ? ' · '.$row->group->name.($row->min_qty !== null && $row->min_qty > 1 ? ', '.__('admin_group_prices.history.from_qty', ['qty' => $row->min_qty]) : '') : ''),
                'change' => PriceHistoryResource::change($row),
                'source' => $row->source->label(),
            ])
            ->all();

        return [
            'rows' => $rows,
            'url' => PriceHistoryResource::getUrl('index', ['filters' => ['product' => ['search' => $record->sku]]]),
        ];
    }

    /**
     * @return list<string>
     */
    private static function brands(): array
    {
        return Product::query()
            ->whereNotNull('brand')
            ->where('brand', '!=', '')
            ->distinct()
            ->orderBy('brand')
            ->limit(500)
            ->pluck('brand')
            ->all();
    }
}
