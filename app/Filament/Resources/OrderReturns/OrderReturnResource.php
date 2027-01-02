<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns;

use App\Enums\StockDocumentStatus;
use App\Filament\Resources\OrderReturns\Pages\CreateOrderReturn;
use App\Filament\Resources\OrderReturns\Pages\EditOrderReturn;
use App\Filament\Resources\OrderReturns\Pages\ListOrderReturns;
use App\Filament\Resources\OrderReturns\Pages\ViewOrderReturn;
use App\Filament\Resources\OrderReturns\Schemas\OrderReturnForm;
use App\Filament\Resources\OrderReturns\Schemas\OrderReturnInfolist;
use App\Filament\Resources\OrderReturns\Tables\OrderReturnsTable;
use App\Filament\Support\EmptyState;
use App\Http\Middleware\RequireWarehouseFeature;
use App\Models\OrderReturn;
use App\Policies\OrderReturnPolicy;
use App\Settings\WarehouseSettings;
use BackedEnum;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * «Продажи → Возвраты» (RT-01, RT-21). It exists only while returns are on: routes answer 404 otherwise; the rights are
 * those of {@see OrderReturnPolicy} and are checked again by the service on every write. A return starts from an order.
 */
class OrderReturnResource extends Resource
{
    protected static ?string $model = OrderReturn::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $slug = 'order-returns';

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?int $navigationSort = 25;

    protected static bool $isGloballySearchable = false;

    public static function getRouteMiddleware(Panel $panel): string|array
    {
        return [RequireWarehouseFeature::class.':returns_enabled'];
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getModelLabel(): string
    {
        return __('returns.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('returns.title');
    }

    public static function canAccess(): bool
    {
        return app(WarehouseSettings::class)->returns_enabled && parent::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof OrderReturn && $record->status === StockDocumentStatus::Draft && parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        return OrderReturnForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return OrderReturnInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(OrderReturnsTable::configure($table), 'order_returns');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrderReturns::route('/'),
            'create' => CreateOrderReturn::route('/create'),
            'view' => ViewOrderReturn::route('/{record}'),
            'edit' => EditOrderReturn::route('/{record}/edit'),
        ];
    }
}
