<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings;

use App\Filament\Resources\Mailings\Pages\CreateMailing;
use App\Filament\Resources\Mailings\Pages\EditMailing;
use App\Filament\Resources\Mailings\Pages\ListMailings;
use App\Filament\Resources\Mailings\Pages\ViewMailing;
use App\Filament\Resources\Mailings\Schemas\MailingForm;
use App\Filament\Resources\Mailings\Schemas\MailingInfolist;
use App\Filament\Resources\Mailings\Tables\MailingsTable;
use App\Filament\Support\EmptyState;
use App\Http\Middleware\EnsureMailingsEnabled;
use App\Models\Mailing;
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
 * «Продвижение → Рассылки» (ML-13…ML-22). Access by MailingPolicy; the routes answer 404 while mailings are off.
 */
class MailingResource extends Resource
{
    protected static ?string $model = Mailing::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 85;

    protected static ?string $slug = 'mailings';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function getRouteMiddleware(Panel $panel): string|array
    {
        return [...Arr::wrap(parent::getRouteMiddleware($panel)), EnsureMailingsEnabled::class];
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('promo_admin.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('mailings.resource.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('mailings.resource.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return MailingForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return MailingInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(MailingsTable::configure($table), 'mailings', [CreateAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMailings::route('/'),
            'create' => CreateMailing::route('/create'),
            'view' => ViewMailing::route('/{record}'),
            'edit' => EditMailing::route('/{record}/edit'),
        ];
    }
}
