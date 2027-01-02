<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceLists;

use App\Filament\Resources\PriceLists\Pages\CreatePriceList;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Filament\Resources\PriceLists\Pages\ListPriceLists;
use App\Filament\Resources\PriceLists\RelationManagers\ItemsRelationManager;
use App\Filament\Support\EmptyState;
use App\Models\PriceList;
use App\Models\User;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Pricing\ContractPrices;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * CP-08: «Прайс-листы по договору». Hidden while contract prices are off (CP-01).
 */
class PriceListResource extends Resource
{
    protected static ?string $model = PriceList::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'contract-price-lists';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCurrencyDollar;

    protected static ?int $navigationSort = 31;

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('b2b.price_lists.plural');
    }

    public static function getModelLabel(): string
    {
        return __('b2b.price_lists.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('b2b.price_lists.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('b2b.price_lists.fields.name'))->required()->maxLength(255),
            TextInput::make('code')->label(__('b2b.price_lists.fields.code'))->helperText(__('b2b.price_lists.hints.code'))->required()->maxLength(64),
            DatePicker::make('valid_from')->label(__('b2b.price_lists.fields.valid_from'))->helperText(__('b2b.price_lists.hints.valid_from')),
            DatePicker::make('valid_until')->label(__('b2b.price_lists.fields.valid_until'))->helperText(__('b2b.price_lists.hints.valid_until')),
            Toggle::make('is_active')->label(__('b2b.price_lists.fields.is_active'))->default(true)->helperText(__('b2b.price_lists.hints.is_active')),
            Textarea::make('note')->label(__('b2b.price_lists.fields.note'))->maxLength(2000)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'price_lists', [CreateAction::make()])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount(['items', 'customers']))
            ->defaultSort('name')
            ->description(__('b2b.price_lists.hints.sorting'))
            ->columns([
                TextColumn::make('name')->label(__('b2b.price_lists.fields.name'))->searchable()->sortable(),
                TextColumn::make('code')->label(__('b2b.price_lists.fields.code'))->searchable(),
                IconColumn::make('is_active')->label(__('b2b.price_lists.fields.is_active'))->boolean(),
                TextColumn::make('term')->label(__('b2b.price_lists.fields.term'))->state(fn (PriceList $record): string => self::term($record)),
                TextColumn::make('items_count')->label(__('b2b.price_lists.fields.rows')),
                TextColumn::make('customers_count')->label(__('b2b.price_lists.fields.customers')),
            ])
            ->recordActions([
                EditAction::make(),
                self::deleteAction(),
            ]);
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalHeading(__('b2b.price_lists.delete_title'))
            // CP-08: the number of assignments is shown before the list is removed.
            ->modalDescription(fn (PriceList $record): string => __('b2b.price_lists.delete_confirm', ['count' => $record->assignments()]))
            ->using(function (PriceList $record): bool {
                app(PriceListService::class)->delete(self::actor(), $record);

                return true;
            });
    }

    public static function term(PriceList $list): string
    {
        $from = $list->valid_from?->format('d.m.Y');
        $until = $list->valid_until?->format('d.m.Y');

        $text = match (true) {
            $from !== null && $until !== null => $from.' – '.$until,
            $until !== null => __('b2b.price_lists.term.until', ['date' => $until]),
            $from !== null => __('b2b.price_lists.term.from', ['date' => $from]),
            default => __('b2b.price_lists.term.none'),
        };

        return $list->valid_until !== null && $list->valid_until->toDateString() < ContractPrices::today() ? __('b2b.price_lists.term.expired', ['term' => $text]) : $text;
    }

    public static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    public static function getRelations(): array
    {
        return [ItemsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPriceLists::route('/'),
            'create' => CreatePriceList::route('/create'),
            'edit' => EditPriceList::route('/{record}/edit'),
        ];
    }
}
