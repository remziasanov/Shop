<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceLists\RelationManagers;

use App\Filament\Resources\PriceLists\PriceListResource;
use App\Models\CustomerGroup;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\B2b\PriceLists\PriceListRows;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Pricing\PriceResolver;
use App\Services\Variants\VariantLabel;
use App\Services\Warehouse\UnitSearch;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * CP-08: the rows of a price list, with the retail price and the price of a chosen group for comparison. Writes go through
 * {@see PriceListService}.
 */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('b2b.price_lists.rows_title');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('b2b.price_lists.rows_empty'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['product', 'variant']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('sku')->label(__('b2b.price_lists.columns.sku'))
                    ->state(fn (PriceListItem $record): string => (string) ($record->variant->sku ?? $record->product->sku ?? ''))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';

                        return $query->where(fn (Builder $inner) => $inner
                            ->whereHas('product', fn (Builder $p) => $p->whereRaw("sku like ? escape '!'", [$like])->orWhereRaw("name like ? escape '!'", [$like]))
                            ->orWhereHas('variant', fn (Builder $v) => $v->whereRaw("sku like ? escape '!'", [$like])));
                    }),
                TextColumn::make('name')->label(__('b2b.price_lists.columns.name'))->wrap()
                    ->state(fn (PriceListItem $record): string => self::unitName($record)),
                TextColumn::make('min_qty')->label(__('b2b.price_lists.columns.qty'))->alignEnd(),
                TextColumn::make('price')->label(__('b2b.price_lists.columns.price'))->alignEnd()
                    ->state(fn (PriceListItem $record): string => Money::format(Money::fromRubles($record->price))),
                TextColumn::make('retail')->label(__('b2b.price_lists.columns.retail'))->alignEnd()
                    ->state(fn (PriceListItem $record): string => ($unit = $record->variant ?? $record->product) === null ? '—' : Money::format($unit->retailPriceKopecks())),
                TextColumn::make('group_price')->label(__('b2b.price_lists.columns.group_price'))->alignEnd()
                    ->state(fn (PriceListItem $record, RelationManager $livewire): string => self::groupPrice($record, (int) ($livewire->getTableFilterState('group')['value'] ?? 0))),
            ])
            ->filters([
                SelectFilter::make('group')
                    ->label(__('b2b.price_lists.filters.group'))
                    ->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all())
                    // Only chooses the group of the comparison column.
                    ->query(fn (Builder $query): Builder => $query),
            ])
            ->headerActions([$this->rowAction('add')])
            ->recordActions([
                $this->rowAction('edit'),
                Action::make('remove')
                    ->label(__('b2b.price_lists.actions.remove'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('help_actions.customers.price_row_delete'))
                    ->visible(fn (): bool => $this->editable())
                    ->action(fn (PriceListItem $record) => app(PriceListService::class)->removeRow(PriceListResource::actor(), $record)),
            ]);
    }

    private function rowAction(string $name): Action
    {
        $edit = $name === 'edit';

        return Action::make($name)
            ->label(__($edit ? 'b2b.price_lists.actions.edit_row' : 'b2b.price_lists.actions.add_row'))
            ->icon($edit ? Heroicon::OutlinedPencil : Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->editable())
            ->fillForm(fn (?PriceListItem $record): array => $record === null ? ['min_qty' => 1] : [
                'unit' => ($record->variant_id === null ? 'p:'.$record->product_id : 'v:'.$record->variant_id),
                'min_qty' => $record->min_qty,
                'price' => $record->price,
            ])
            ->schema([
                Select::make('unit')
                    ->label(__('b2b.price_lists.fields.unit'))
                    ->helperText(__('b2b.price_lists.hints.unit'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => self::searchUnits($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::unitTitle((string) $value))
                    ->disabled($edit)
                    ->required(),
                TextInput::make('min_qty')->label(__('b2b.price_lists.columns.qty'))->integer()->minValue(1)->maxValue(PriceListRows::MAX_QTY)->helperText(__('b2b.price_lists.hints.min_qty'))->disabled($edit)->required(),
                TextInput::make('price')->label(__('b2b.price_lists.columns.price'))->helperText(__('b2b.price_lists.hints.price'))->required()->maxLength(16),
            ])
            ->action(function (array $data, ?PriceListItem $record, Action $action): void {
                /** @var PriceList $list */
                $list = $this->getOwnerRecord();

                if ($record === null) {
                    [$kind, $id] = array_pad(explode(':', (string) $data['unit'], 2), 2, '');
                    $variant = $kind === 'v' ? ProductVariant::query()->find((int) $id) : null;
                    $productId = $variant === null ? (int) $id : $variant->product_id;
                    $variantId = $variant?->id;
                    $minQty = (int) $data['min_qty'];
                } else {
                    [$productId, $variantId, $minQty] = [$record->product_id, $record->variant_id, $record->min_qty];
                }

                $service = app(PriceListService::class);

                try {
                    $service->setRow(PriceListResource::actor(), $list, $productId, $variantId, $minQty, (string) $data['price']);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title((string) collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }

                $unit = $variantId === null ? Product::query()->find($productId) : ProductVariant::query()->find($variantId);
                $kopecks = PriceListService::kopecks((string) $data['price']);

                if ($unit !== null && $kopecks !== null) {
                    foreach ($service->warnings($unit, $kopecks) as $warning) {
                        Notification::make()->warning()->title($warning)->persistent()->send();
                    }
                }
            });
    }

    /**
     * Units of the search: cards with variants are offered too, their row serves the variants without rows (CP-06).
     *
     * @return array<string, string>
     */
    private static function searchUnits(string $term): array
    {
        $units = app(UnitSearch::class)->search($term);
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($term)).'%';
        $cards = Product::query()
            ->where(fn (Builder $query) => $query->where('has_variants', true)->orWhereNotNull('bundle_parts_price'))
            ->where(fn (Builder $query) => $query->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
            ->orderBy('name')->limit(20)->get(['id', 'sku', 'name']);

        foreach ($cards as $card) {
            $units = ['p:'.$card->id => $card->sku.' — '.$card->name] + $units;
        }

        return $units;
    }

    private static function unitTitle(string $key): ?string
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');

        if ($kind === 'v') {
            $variant = ProductVariant::query()->with('product')->find((int) $id);

            return $variant === null ? null : $variant->sku.' — '.$variant->product->name.' ('.app(VariantLabel::class)->for($variant).')';
        }

        $product = Product::query()->find((int) $id);

        return $product === null ? null : $product->sku.' — '.$product->name;
    }

    private static function unitName(PriceListItem $record): string
    {
        $name = (string) ($record->product->name ?? '');

        return $record->variant === null ? $name : $name.' ('.app(VariantLabel::class)->for($record->variant).')';
    }

    private static function groupPrice(PriceListItem $record, int $groupId): string
    {
        $group = $groupId > 0 ? CustomerGroup::query()->find($groupId) : null;
        $unit = $record->variant ?? $record->product;

        if ($group === null || $unit === null) {
            return '—';
        }

        if ($record->variant !== null && $record->product !== null) {
            $record->variant->setRelation('product', $record->product);
        }

        return Money::format(app(PriceResolver::class)->resolve($unit, $group, $record->min_qty)->unitPrice);
    }

    private function editable(): bool
    {
        return Gate::allows('update', $this->getOwnerRecord());
    }
}
