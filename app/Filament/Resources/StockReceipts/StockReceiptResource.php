<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts;

use App\Filament\Resources\StockReceipts\Pages\CreateStockReceipt;
use App\Filament\Resources\StockReceipts\Pages\EditStockReceipt;
use App\Filament\Resources\StockReceipts\Pages\ListStockReceipts;
use App\Filament\Resources\StockReceipts\Pages\ViewStockReceipt;
use App\Filament\Resources\StockReceipts\RelationManagers\ReceiptItemsRelationManager;
use App\Filament\Resources\StockReceipts\Schemas\StockReceiptForm;
use App\Filament\Resources\StockReceipts\Schemas\StockReceiptInfolist;
use App\Filament\Resources\StockReceipts\Tables\StockReceiptsTable;
use App\Filament\Support\EmptyState;
use App\Http\Middleware\RequireWarehouseFeature;
use App\Models\StockReceipt;
use App\Policies\StockReceiptPolicy;
use App\Settings\WarehouseSettings;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * «Склад → Приёмки» (RC-01…RC-11). It exists only while receiving is on: routes answer 404 otherwise; the rights are
 * those of {@see StockReceiptPolicy} and are checked again by the service on every write.
 */
class StockReceiptResource extends Resource
{
    protected static ?string $model = StockReceipt::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?string $slug = 'stock-receipts';

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?int $navigationSort = 20;

    protected static bool $isGloballySearchable = false;

    public static function getRouteMiddleware(Panel $panel): string|array
    {
        return [RequireWarehouseFeature::class.':receiving_enabled'];
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.warehouse');
    }

    public static function getModelLabel(): string
    {
        return __('receiving.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('receiving.title');
    }

    public static function canAccess(): bool
    {
        return app(WarehouseSettings::class)->receiving_enabled && parent::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof StockReceipt && $record->status->value === 'draft' && parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        return StockReceiptForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return StockReceiptInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(StockReceiptsTable::configure($table), 'stock_receipts', [CreateAction::make()->label(__('receiving.actions.create'))]);
    }

    public static function getRelations(): array
    {
        return [ReceiptItemsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockReceipts::route('/'),
            'create' => CreateStockReceipt::route('/create'),
            'view' => ViewStockReceipt::route('/{record}'),
            'edit' => EditStockReceipt::route('/{record}/edit'),
        ];
    }
}
