<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Tables;

use App\Enums\AgeRestriction;
use App\Enums\SalesMode;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\Support\AddToCollectionBulkAction;
use App\Filament\Resources\Products\Support\BulkPriceChangeAction;
use App\Filament\Resources\Products\Support\BundleDiscountBulkAction;
use App\Filament\Resources\Products\Support\BundleTable;
use App\Filament\Resources\Products\Support\ExportSelectedAction;
use App\Filament\Resources\Products\Support\GroupPriceBulkAction;
use App\Filament\Resources\Products\Support\RemoveAttributeBulkAction;
use App\Filament\Resources\Products\Support\SetAttributeBulkAction;
use App\Filament\Resources\Products\Support\SetMeasuresBulkAction;
use App\Filament\Support\MeasureFields;
use App\Models\Product;
use App\Models\StockSubscription;
use App\Services\Age\AgeGate;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Bundles\BundleAggregator;
use App\Services\Bundles\BundleFeatures;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\ProductDuplicator;
use App\Services\Delivery\DimensionSummary;
use App\Services\Delivery\ItemMeasures;
use App\Services\Delivery\Measure;
use App\Services\Home\HomePageRenderer;
use App\Services\Media\ImageProcessor;
use App\Services\Pricing\PriceRuleRecalculator;
use App\Services\Sales\SalesModeResolver;
use App\Services\Seo\SitemapRebuild;
use App\Services\Warehouse\LowStockThreshold;
use App\Settings\OrderDeskSettings;
use App\Settings\SalesSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Throwable;

/**
 * Product list (AD-40…AD-44).
 */
final class ProductsTable
{
    private const CHUNK = 100;

    public static function configure(Table $table): Table
    {
        return $table
            // Eager loads: no N+1 for the category and the main photo; the sales mode is resolved from the cached tree.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['category:id,name', 'mainImage'])->withCount('variants'))
            ->columns(self::columns())
            ->filters(self::filters())
            ->recordActions([
                EditAction::make(),
                self::openOnSiteAction(),
                self::duplicateAction(),
                RestoreAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make(self::bulkActions()),
            ])
            ->defaultSort('updated_at', 'desc')
            ->recordUrl(fn (Product $record): ?string => $record->trashed() ? null : ProductResource::getUrl('edit', ['record' => $record]));
    }

    public static function openOnSiteAction(): Action
    {
        return Action::make('open_site')
            ->label(__('admin_products.actions.open_site'))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->url(fn (Product $record): ?string => Route::has('product.show') ? route('product.show', [$record->slug]) : null)
            ->openUrlInNewTab()
            ->visible(fn (Product $record): bool => Route::has('product.show') && ! $record->trashed());
    }

    public static function duplicateAction(): Action
    {
        return Action::make('duplicate')
            ->label(__('admin_products.actions.duplicate'))
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->requiresConfirmation()
            ->visible(fn (Product $record): bool => ! $record->trashed())
            ->action(function (Product $record): void {
                try {
                    $copy = app(ProductDuplicator::class)->duplicate($record);
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->danger()->title(__('admin_products.actions.duplicate_failed'))->send();

                    return;
                }

                Notification::make()->success()->title(__('admin_products.actions.duplicated', ['sku' => $copy->sku]))->send();
            });
    }

    /**
     * @return list<Column>
     */
    private static function columns(): array
    {
        return [
            ImageColumn::make('mainImage.path_small')
                ->label(__('admin_products.table.photo'))
                ->disk(ImageProcessor::DISK)
                ->imageHeight(48)
                ->square(),
            TextColumn::make('name')
                ->label(__('admin_products.fields.name'))
                ->searchable()
                ->sortable()
                ->limit(60)
                ->wrap()
                ->description(fn (Product $record): ?string => BundleTable::nameNote($record)),
            TextColumn::make('sku')
                ->label(__('admin_products.fields.sku'))
                ->searchable()
                ->sortable()
                ->copyable(),
            // VR-24, 19.4: «N модификаций» for cards with variants.
            TextColumn::make('variants_count')
                ->label(__('admin_variants.table.variants'))
                ->badge()
                ->color('info')
                ->state(fn (Product $record): ?string => $record->has_variants ? trans_choice('admin_variants.table.variants_badge', (int) $record->getAttribute('variants_count'), ['count' => (int) $record->getAttribute('variants_count')]) : null)
                ->placeholder('—'),
            TextColumn::make('category.name')
                ->label(__('admin_products.table.category'))
                ->sortable(),
            TextColumn::make('final_price')
                ->label(__('admin_products.table.price'))
                ->sortable()
                // 19.4: a card with variants shows the range «от – до» of its active variants.
                ->formatStateUsing(fn (string $state, Product $record): string => self::priceRange($record) ?? Money::format(Money::fromRubles($state)))
                ->description(fn (Product $record): ?string => ! $record->has_variants && Money::fromRubles($record->base_price) !== Money::fromRubles($record->final_price)
                    ? __('admin_products.table.base_price_under', ['price' => Money::format(Money::fromRubles($record->base_price))])
                    : null),
            TextColumn::make('stock_qty')
                ->label(__('admin_products.table.stock'))
                ->sortable()
                ->state(fn (Product $record): string => match (true) {
                    $record->isBundle() => BundleTable::stockState($record),
                    $record->stock_qty === null => __('admin_products.table.stock_untracked'),
                    default => $record->availableQty().' / '.$record->stock_qty,
                }),
            // AG-12: red = the product's own level, gray = inherited from its category.
            TextColumn::make('age_restriction')
                ->label(__('age_gate.admin.column'))
                ->badge()
                ->state(fn (Product $record): ?string => app(AgeRestrictionResolver::class)->forProduct($record)?->badge())
                ->placeholder('—')
                ->color(fn (Product $record): string => $record->age_restriction === null ? 'gray' : 'danger'),
            TextColumn::make('effective_mode')
                ->label(__('admin_products.table.mode'))
                ->state(fn (Product $record): string => app(SalesModeResolver::class)->resolve($record)->label())
                ->wrap(),
            ToggleColumn::make('is_active')
                ->label(__('admin_products.fields.is_active'))
                ->disabled(fn (Product $record): bool => ! Gate::allows('update', $record))
                // BN-07: an inline switch cannot ask, so a component is switched off where the question can be asked.
                ->updateStateUsing(function (Product $record, mixed $state): bool {
                    abort_unless(Gate::allows('update', $record), 403);

                    $warning = $state ? null : BundleTable::warning([$record->id]);

                    if ($warning !== null) {
                        Notification::make()->warning()->title($warning)->body(__('bundles.admin.deactivate_in_card'))->send();

                        return true;
                    }

                    $record->is_active = (bool) $state;
                    $record->save();

                    return $record->is_active;
                }),
            // WL-10: signed-in customers only; never who.
            TextColumn::make('wishlist_items_count')
                ->label(__('wishlist.admin.column'))
                ->counts('wishlistItems')
                ->numeric()
                ->sortable()
                ->headerTooltip(__('wishlist.admin.column_hint'))
                ->toggleable(isToggledHiddenByDefault: true),
            // LS-05: the effective threshold of the card (LS-02).
            TextColumn::make('low_stock_threshold')
                ->label(__('admin_products.table.low_stock_threshold'))
                ->state(fn (Product $record): int => app(LowStockThreshold::class)->of($record))
                ->alignEnd()
                ->toggleable(isToggledHiddenByDefault: true)
                ->visible(fn (): bool => app(WarehouseSettings::class)->low_stock_enabled),
            // WD-08: the weight used for a unit of the card.
            TextColumn::make('weight_g')
                ->label(__('delivery.fields.column'))
                ->state(fn (Product $record): string => Measure::formatWeight(app(ItemMeasures::class)->for($record)->weightG))
                ->alignEnd()
                ->toggleable(isToggledHiddenByDefault: true)
                ->visible(fn (): bool => MeasureFields::visible()),
            // BS-10: waiting «back in stock» requests.
            TextColumn::make('stock_subscriptions_count')
                ->label(__('back_in_stock.admin.column'))
                ->counts(['stockSubscriptions' => fn (Builder $query) => $query->whereNull('notified_at')->where('expires_at', '>', now())])
                ->numeric()
                ->sortable()
                ->visible(fn (): bool => Gate::allows('viewAny', StockSubscription::class))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('updated_at')
                ->label(__('admin_products.fields.updated_at'))
                ->dateTime()
                ->sortable(),
        ];
    }

    /**
     * @return list<BaseFilter>
     */
    private static function filters(): array
    {
        return [
            SelectFilter::make('category_id')
                ->label(__('admin_products.filters.category'))
                ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                ->searchable()
                ->query(function (Builder $query, array $data): Builder {
                    $id = $data['value'] ?? null;

                    return filled($id)
                        ? $query->whereIn('products.category_id', app(CategoryTree::class)->descendantIds((int) $id))
                        : $query;
                }),
            TernaryFilter::make('is_active')
                ->label(__('admin_products.filters.active')),
            SelectFilter::make('stock')
                ->label(__('admin_products.filters.stock'))
                ->options(fn (): array => [
                    'in' => __('admin_products.filters.stock_in'),
                    'out' => __('admin_products.filters.stock_out'),
                    'untracked' => __('admin_products.filters.stock_untracked'),
                    // RP-20: only while saved views are on.
                    ...(self::lowShown() ? ['low' => __('admin_products.filters.stock_low')] : []),
                    // LS-05: «Мало и закончились», with the thresholds on.
                    ...(app(WarehouseSettings::class)->low_stock_enabled ? ['reorder' => __('admin_products.filters.stock_reorder')] : []),
                ])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'in' => $query->whereNotNull('stock_qty')->whereRaw('stock_qty - reserved_qty > 0'),
                    'out' => $query->whereNotNull('stock_qty')->whereRaw('stock_qty - reserved_qty <= 0'),
                    'untracked' => $query->whereNull('stock_qty'),
                    'low' => self::lowShown() ? self::lowStock($query) : $query,
                    'reorder' => app(WarehouseSettings::class)->low_stock_enabled ? self::lowStock($query, andOut: true) : $query,
                    default => $query,
                }),
            // WD-08.
            SelectFilter::make('weight')
                ->label(__('delivery.fields.column'))
                ->options(fn (): array => [
                    DimensionSummary::OWN => __('delivery.filter.own'),
                    DimensionSummary::CATEGORY => __('delivery.filter.category'),
                    DimensionSummary::NONE => __('delivery.filter.none'),
                ])
                ->query(fn (Builder $query, array $data): Builder => app(DimensionSummary::class)->filter($query, $data['value'] ?? null))
                ->visible(fn (): bool => MeasureFields::visible()),
            // Filters on the mode set on the product itself, not on the effective (inherited) one.
            SelectFilter::make('sales_mode')
                ->label(__('admin_products.filters.sales_mode'))
                ->options(['inherit' => __('admin_products.filters.sales_mode_inherit')] + SalesMode::options())
                ->query(function (Builder $query, array $data): Builder {
                    $value = $data['value'] ?? null;

                    return match (true) {
                        blank($value) => $query,
                        $value === 'inherit' => $query->whereNull('sales_mode'),
                        default => $query->where('sales_mode', $value),
                    };
                }),
            // AG-12: own level (16 / 18), inherited from a category, none at all, or any restriction.
            SelectFilter::make('age_restriction')
                ->label(__('age_gate.admin.field'))
                ->options([
                    'none' => __('age_gate.admin.filter_none'),
                    '16' => AgeRestriction::Age16->label(),
                    '18' => AgeRestriction::Age18->label(),
                    'inherited' => __('age_gate.admin.filter_inherited'),
                    'any' => __('age_gate.admin.filter_any'),
                ])
                ->query(function (Builder $query, array $data): Builder {
                    $value = $data['value'] ?? null;
                    $restricted = app(AgeRestrictionResolver::class)->restrictedCategoryIds();

                    return match (true) {
                        blank($value) => $query,
                        $value === 'none' => $query->whereNull('products.age_restriction')->whereNotIn('products.category_id', $restricted),
                        $value === 'inherited' => $query->whereNull('products.age_restriction')->whereIn('products.category_id', $restricted),
                        $value === 'any' => $query->where(fn (Builder $q) => $q->whereNotNull('products.age_restriction')->orWhereIn('products.category_id', $restricted)),
                        default => $query->where('products.age_restriction', $value),
                    };
                }),
            SelectFilter::make('flags')
                ->label(__('admin_products.filters.flags'))
                ->multiple()
                ->options([
                    'featured' => __('admin_products.fields.is_featured'),
                    'new' => __('admin_products.fields.is_new'),
                ])
                ->query(function (Builder $query, array $data): Builder {
                    $values = (array) ($data['values'] ?? []);

                    return $query
                        ->when(in_array('featured', $values, true), fn (Builder $q) => $q->where('is_featured', true))
                        ->when(in_array('new', $values, true), fn (Builder $q) => $q->where('is_new', true));
                }),
            Filter::make('with_variants')
                ->label(__('admin_variants.table.filter_with_variants'))
                ->toggle()
                ->query(fn (Builder $query): Builder => $query->where('products.has_variants', true)),
            Filter::make('no_photos')
                ->label(__('admin_products.filters.no_photos'))
                ->toggle()
                ->query(fn (Builder $query): Builder => $query->whereDoesntHave('images')),
            Filter::make('no_cost')
                ->label(__('admin_products.filters.no_cost'))
                ->toggle()
                ->visible(fn (): bool => app(OrderDeskSettings::class)->saved_views_enabled)
                // RP-20: a card with variants counts when neither the card nor an active variant has the price.
                ->query(fn (Builder $query): Builder => $query->whereNull('products.cost_price')
                    ->where(fn (Builder $query) => $query->where('products.has_variants', false)
                        ->orWhereHas('variants', fn (Builder $variants) => $variants->where('is_active', true)->whereNull('cost_price')))),
            Filter::make('on_sale')
                ->label(__('admin_products.filters.on_sale'))
                ->toggle()
                ->query(fn (Builder $query): Builder => $query->whereNotNull('display_old_price')),
            Filter::make('price')
                ->schema([
                    TextInput::make('from')->label(__('admin_products.filters.price_from'))->inputMode('decimal'),
                    TextInput::make('to')->label(__('admin_products.filters.price_to'))->inputMode('decimal'),
                ])
                ->columns(2)
                ->query(function (Builder $query, array $data): Builder {
                    $from = self::rubles($data['from'] ?? null);
                    $to = self::rubles($data['to'] ?? null);

                    return $query
                        ->when($from !== null, fn (Builder $q) => $q->where('final_price', '>=', $from))
                        ->when($to !== null, fn (Builder $q) => $q->where('final_price', '<=', $to));
                })
                ->indicateUsing(function (array $data): array {
                    $indicators = [];

                    if (($from = self::rubles($data['from'] ?? null)) !== null) {
                        $indicators[] = __('admin_products.filters.price_indicator_from', ['price' => Money::format(Money::fromRubles($from))]);
                    }

                    if (($to = self::rubles($data['to'] ?? null)) !== null) {
                        $indicators[] = __('admin_products.filters.price_indicator_to', ['price' => Money::format(Money::fromRubles($to))]);
                    }

                    return $indicators;
                }),
            SelectFilter::make('brand')
                ->label(__('admin_products.filters.brand'))
                ->multiple()
                ->searchable()
                ->options(fn (): array => Product::query()
                    ->whereNotNull('brand')
                    ->where('brand', '!=', '')
                    ->distinct()
                    ->orderBy('brand')
                    ->limit(500)
                    ->pluck('brand', 'brand')
                    ->all()),
            ...BundleTable::filters(),
            TrashedFilter::make(),
        ];
    }

    /**
     * RP-19: tracked stock with 1 to «Мало на складе» units available; a card with variants by its active variants.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private static function lowStock(Builder $query, bool $andOut = false): Builder
    {
        $threshold = (int) app(SalesSettings::class)->low_stock_threshold;
        $own = app(WarehouseSettings::class)->low_stock_enabled;

        // LS-03: with the thresholds on, the unit's own one, for a variant then the card's, then the shop-wide one.
        $condition = function (Builder $query, string $table, string $bound) use ($andOut, $threshold): Builder {
            $available = $table.'.stock_qty - '.$table.'.reserved_qty';
            $query->whereNotNull($table.'.stock_qty');

            return $andOut
                ? $query->whereRaw($available.' <= '.$bound.' and '.$bound.' > 0', [$threshold, $threshold])
                : $query->whereRaw($available.' between 1 and '.$bound, [$threshold]);
        };
        $productBound = $own ? 'coalesce(products.low_stock_threshold, ?)' : '?';
        $variantBound = $own ? 'coalesce(product_variants.low_stock_threshold, products.low_stock_threshold, ?)' : '?';

        return $query->where(fn (Builder $query) => $query
            ->where(function (Builder $query) use ($condition, $productBound): void {
                $condition($query->where('products.has_variants', false), 'products', $productBound);
                // LS: a bundle has no threshold of its own (BN-16).
                app(BundleFeatures::class)->excludeBundles($query, 'products.kind');
            })
            ->orWhere(fn (Builder $query) => $query->where('products.has_variants', true)
                ->whereHas('variants', fn (Builder $variants) => $condition($variants->where('product_variants.is_active', true), 'product_variants', $variantBound))));
    }

    /** The «Мало» choice: for saved views (RP-19) or with the thresholds on (LS-05). */
    private static function lowShown(): bool
    {
        return app(OrderDeskSettings::class)->saved_views_enabled || app(WarehouseSettings::class)->low_stock_enabled;
    }

    /**
     * @return list<Action|ActionGroup>
     */
    private static function bulkActions(): array
    {
        return [
            AddToCollectionBulkAction::make(),
            self::updateAction('activate', __('admin_products.actions.activate'), Heroicon::OutlinedEye, fn (): array => ['is_active' => true]),
            self::updateAction('deactivate', __('admin_products.actions.deactivate'), Heroicon::OutlinedEyeSlash, fn (): array => ['is_active' => false]),
            self::updateAction(
                'move',
                __('admin_products.actions.move'),
                Heroicon::OutlinedFolderArrowDown,
                fn (array $data): array => ['category_id' => (int) $data['category_id']],
                [
                    Select::make('category_id')
                        ->label(__('admin_products.fields.category'))
                        ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                        ->required()
                        ->searchable()
                        ->native(false),
                ],
                affectsPrice: true,
            ),
            self::updateAction(
                'set_mode',
                __('admin_products.actions.set_mode'),
                Heroicon::OutlinedShoppingCart,
                fn (array $data): array => ['sales_mode' => filled($data['sales_mode'] ?? null) ? (string) $data['sales_mode'] : null],
                [
                    Select::make('sales_mode')
                        ->label(__('admin_products.fields.sales_mode'))
                        ->options(SalesMode::options())
                        ->placeholder(__('admin_products.fields.sales_mode_inherit'))
                        ->native(false),
                ],
            ),
            self::updateAction(
                'set_age',
                __('age_gate.admin.bulk_action'),
                Heroicon::OutlinedShieldCheck,
                fn (array $data): array => ['age_restriction' => AgeRestriction::tryFrom((string) ($data['age_restriction'] ?? ''))?->value],
                [
                    Select::make('age_restriction')
                        ->label(__('age_gate.admin.field'))
                        ->options(AgeRestriction::options())
                        ->placeholder(__('age_gate.admin.none'))
                        ->native(false),
                ],
            ),
            self::updateAction(
                'set_flags',
                __('admin_products.actions.set_flags'),
                Heroicon::OutlinedTag,
                function (array $data): array {
                    $changes = [];

                    foreach (['featured' => 'is_featured', 'new' => 'is_new'] as $key => $column) {
                        $choice = $data[$key] ?? 'keep';

                        if ($choice !== 'keep') {
                            $changes[$column] = $choice === 'on';
                        }
                    }

                    return $changes;
                },
                [
                    self::flagChoice('featured', __('admin_products.actions.flag_featured')),
                    self::flagChoice('new', __('admin_products.actions.flag_new')),
                ],
                affectsPrice: true,
            ),
            SetAttributeBulkAction::make(),
            SetMeasuresBulkAction::make(),
            RemoveAttributeBulkAction::make(),
            BulkPriceChangeAction::make(),
            BundleDiscountBulkAction::make(),
            GroupPriceBulkAction::make(),
            ExportSelectedAction::make(),
            DeleteBulkAction::make()->chunkSelectedRecords(self::CHUNK)
                ->modalDescription(fn (DeleteBulkAction $action): string => trim((string) BundleTable::selectionWarning($action)
                    .' '.__('help_actions.products.delete_many'))),
            RestoreBulkAction::make()->chunkSelectedRecords(self::CHUNK),
            // Force deletion fires the model event that removes the photo files (AD-44).
            BundleTable::guardForceDeleteBulk(ForceDeleteBulkAction::make()->chunkSelectedRecords(self::CHUNK)->modalDescription(__('help_actions.products.force_delete_many'))),
        ];
    }

    /**
     * Bulk action that sets columns on every selected product, processed in chunks of 100 (AD-42).
     * The columns are written with a single UPDATE per chunk (no model events), so when they are inputs of price
     * rule matching (category, flags) `$affectsPrice` queues the price recalculation of the chunk (PR-02).
     *
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $changes
     * @param  list<Component>  $form
     */
    private static function updateAction(string $name, string $label, Heroicon $icon, \Closure $changes, array $form = [], bool $affectsPrice = false): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->requiresConfirmation()
            ->visible(fn (): bool => Gate::allows('bulk', Product::class))
            ->schema($form)
            ->chunkSelectedRecords(self::CHUNK)
            ->deselectRecordsAfterCompletion()
            // BN-07: switching a component off is confirmed with the bundles it breaks named.
            // HN-14: the overwriting actions say that the previous values are not kept.
            ->modalDescription(fn (BulkAction $action): string => match ($name) {
                'move', 'set_mode', 'set_age', 'set_flags' => __('help_actions.products.bulk_'.$name),
                'deactivate' => BundleTable::selectionWarning($action) ?? __('filament-actions::modal.confirmation'),
                default => __('filament-actions::modal.confirmation'),
            })
            ->action(function (Enumerable $records, array $data) use ($changes, $affectsPrice): void {
                abort_unless(Gate::allows('bulk', Product::class), 403);

                $values = $changes($data);

                if ($values === []) {
                    return;
                }

                // With chunking the callback receives a lazy collection of one chunk.
                $ids = $records->map(fn (Model $record): mixed => $record->getKey())->values()->all();

                Product::withTrashed()->whereKey($ids)->update($values);
                // No model events: the bundles of these components follow (BN-14).
                app(BundleAggregator::class)->touch(array_map(intval(...), $ids));
                HomePageRenderer::forget();
                AgeGate::forgetCache();

                // No model events here: the guest sitemap depends on activity and category (CG-15).
                if (array_key_exists('is_active', $values) || array_key_exists('category_id', $values)) {
                    SitemapRebuild::request();
                }

                if ($affectsPrice) {
                    app(PriceRuleRecalculator::class)->dispatch($ids);
                }

                Notification::make()->success()->title(__('admin_products.actions.done', ['count' => count($ids)]))->send();
            });
    }

    private static function flagChoice(string $name, string $label): ToggleButtons
    {
        return ToggleButtons::make($name)
            ->label($label)
            ->options([
                'keep' => __('admin_products.actions.flag_keep'),
                'on' => __('admin_products.actions.flag_on'),
                'off' => __('admin_products.actions.flag_off'),
            ])
            ->default('keep')
            ->inline();
    }

    /**
     * «1 000 ₽ – 1 500 ₽» for a card with variants whose active variants have different prices; null otherwise.
     */
    private static function priceRange(Product $product): ?string
    {
        if (! $product->has_variants || $product->final_price_max === null) {
            return null;
        }

        $min = Money::fromRubles($product->final_price);
        $max = Money::fromRubles($product->final_price_max);

        return $min === $max ? null : Money::format($min).' – '.Money::format($max);
    }

    /**
     * Normalized rubles string ("1290.00") or null for empty/invalid input.
     */
    private static function rubles(mixed $input): ?string
    {
        if (! is_string($input) || trim($input) === '') {
            return null;
        }

        try {
            return Money::toRubles(Money::fromRubles($input));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
