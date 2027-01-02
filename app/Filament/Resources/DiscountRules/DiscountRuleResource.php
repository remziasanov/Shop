<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules;

use App\Filament\Resources\DiscountRules\Pages\CreateDiscountRule;
use App\Filament\Resources\DiscountRules\Pages\EditDiscountRule;
use App\Filament\Resources\DiscountRules\Pages\ListDiscountRules;
use App\Filament\Resources\DiscountRules\Pages\ViewDiscountRule;
use App\Filament\Resources\DiscountRules\Schemas\DiscountRuleForm;
use App\Filament\Resources\DiscountRules\Schemas\DiscountRuleInfolist;
use App\Filament\Resources\DiscountRules\Tables\DiscountRulesTable;
use App\Filament\Support\EmptyState;
use App\Models\DiscountRule;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * DS-23: «Автоскидки», group «Продвижение», after the promo codes. Rights: `discount_rules.view|create|update|delete`.
 */
class DiscountRuleResource extends Resource
{
    protected static ?string $model = DiscountRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $slug = 'discount-rules';

    protected static ?int $navigationSort = 15;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('promo_admin.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('discounts.admin.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('discounts.title');
    }

    public static function form(Schema $schema): Schema
    {
        return DiscountRuleForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DiscountRuleInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(DiscountRulesTable::configure($table), 'discount_rules', [CreateAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDiscountRules::route('/'),
            'create' => CreateDiscountRule::route('/create'),
            'view' => ViewDiscountRule::route('/{record}'),
            'edit' => EditDiscountRule::route('/{record}/edit'),
        ];
    }
}
