<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments;

use App\Filament\Resources\CustomerSegments\Pages\CreateCustomerSegment;
use App\Filament\Resources\CustomerSegments\Pages\EditCustomerSegment;
use App\Filament\Resources\CustomerSegments\Pages\ListCustomerSegments;
use App\Filament\Resources\CustomerSegments\Pages\ViewCustomerSegment;
use App\Filament\Resources\CustomerSegments\RelationManagers\MembersRelationManager;
use App\Filament\Resources\CustomerSegments\Schemas\SegmentForm;
use App\Filament\Resources\CustomerSegments\Schemas\SegmentInfolist;
use App\Filament\Resources\CustomerSegments\Tables\SegmentsTable;
use App\Filament\Support\EmptyState;
use App\Http\Middleware\EnsureSegmentsEnabled;
use App\Models\CustomerSegment;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use UnitEnum;

/**
 * «Продажи → Сегменты» (SG-01, SG-07). Access by CustomerSegmentPolicy; the routes answer 404 while segments are off.
 */
class CustomerSegmentResource extends Resource
{
    protected static ?string $model = CustomerSegment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 35;

    protected static ?string $slug = 'segments';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function getRouteMiddleware(Panel $panel): string|array
    {
        return [...Arr::wrap(parent::getRouteMiddleware($panel)), EnsureSegmentsEnabled::class];
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getModelLabel(): string
    {
        return __('segments.resource.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('segments.resource.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return SegmentForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return SegmentInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(SegmentsTable::configure($table), 'customer_segments', [CreateAction::make()]);
    }

    public static function getRelations(): array
    {
        return [MembersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomerSegments::route('/'),
            'create' => CreateCustomerSegment::route('/create'),
            'view' => ViewCustomerSegment::route('/{record}'),
            'edit' => EditCustomerSegment::route('/{record}/edit'),
        ];
    }
}
