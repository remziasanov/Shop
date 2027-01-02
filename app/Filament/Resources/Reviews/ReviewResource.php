<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reviews;

use App\Enums\ReviewStatus;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\Reviews\Pages\ViewReview;
use App\Filament\Resources\Reviews\Schemas\ReviewInfolist;
use App\Filament\Resources\Reviews\Tables\ReviewsTable;
use App\Filament\Support\EmptyState;
use App\Models\Review;
use App\Services\Users\PermissionService;
use App\Settings\ReviewSettings;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

/**
 * «Отзывы» under «Продвижение» (RV-12): the queue and the decisions. It exists only while reviews are on (RV-01); the
 * rules and the writes are in ReviewModeration, which checks the rights again.
 */
class ReviewResource extends Resource
{
    protected static ?string $model = Review::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?int $navigationSort = 40;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('promo_admin.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('reviews.admin.plural');
    }

    public static function getModelLabel(): string
    {
        return __('reviews.admin.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('reviews.admin.plural');
    }

    public static function canAccess(): bool
    {
        return app(ReviewSettings::class)->enabled && parent::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /** The number of reviews waiting for a decision. */
    public static function pendingCount(): int
    {
        return Review::query()->where('status', ReviewStatus::Pending->value)->count();
    }

    public static function getNavigationBadge(): ?string
    {
        if (! app(ReviewSettings::class)->enabled || ! app(PermissionService::class)->allowsCurrent('reviews.view')) {
            return null;
        }

        $count = self::pendingCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('reviews.admin.badge_tooltip');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'product' => fn (Relation $query) => $query->withoutGlobalScope(SoftDeletingScope::class),
            'photos',
            // The link to the customer is built from the public id (the route key of customers).
            'customer:id,uuid',
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReviewInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(ReviewsTable::configure($table), 'reviews');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviews::route('/'),
            'view' => ViewReview::route('/{record}'),
        ];
    }
}
