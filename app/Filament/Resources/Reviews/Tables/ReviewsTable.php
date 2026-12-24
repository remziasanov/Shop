<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reviews\Tables;

use App\Enums\ReviewFlag;
use App\Enums\ReviewStatus;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Reviews\Actions\ReviewActions;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Models\Category;
use App\Models\Review;
use App\Services\Reviews\ReviewQuery;
use App\Services\Users\PermissionService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

/**
 * RV-12: the list of reviews, the oldest waiting ones first.
 */
final class ReviewsTable
{
    public const TOGGLES = ['with_photos', 'with_flags', 'without_reply', 'verified', 'cancelled_after'];

    public static function configure(Table $table): Table
    {
        return $table
            ->columns(self::columns())
            ->defaultSort(fn (Builder $query, Component $livewire): Builder => ($livewire->activeTab ?? null) === ReviewStatus::Pending->value
                ? $query->orderBy('reviews.created_at')->orderBy('reviews.id')
                : $query->orderByDesc('reviews.created_at')->orderByDesc('reviews.id'))
            ->searchable()
            ->searchUsing(function (Builder $query, string $search): void {
                ReviewQuery::search($query, $search);
            })
            ->filters(self::filters())
            ->recordUrl(fn (Review $record): string => ReviewResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                ReviewActions::publish(),
                ReviewActions::reject(),
                ReviewActions::restore(),
                ReviewActions::hide(),
                ReviewActions::reply(),
                ReviewActions::delete(),
                ViewAction::make(),
                Action::make('on_site')
                    ->label(__('reviews.admin.actions.on_site'))
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->visible(fn (Review $record): bool => $record->product->deleted_at === null)
                    ->url(fn (Review $record): string => route('product.show', $record->product->slug).'#reviews', shouldOpenInNewTab: true),
            ])
            ->toolbarActions([
                BulkActionGroup::make([ReviewActions::bulkPublish(), ReviewActions::bulkReject()]),
            ])
            ->checkIfRecordIsSelectableUsing(fn (Review $record): bool => $record->status !== ReviewStatus::Hidden)
            ->maxSelectableRecords(100);
    }

    /**
     * @return list<TextColumn|ImageColumn>
     */
    private static function columns(): array
    {
        return [
            TextColumn::make('created_at')->label(__('reviews.admin.columns.created_at'))->dateTime('d.m.Y H:i')->sortable(),
            TextColumn::make('product.name')
                ->label(__('reviews.admin.columns.product'))
                ->wrap()
                ->url(fn (Review $record): ?string => ProductResource::canEdit($record->product) ? ProductResource::getUrl('edit', ['record' => $record->product]) : null),
            TextColumn::make('rating')
                ->label(__('reviews.admin.columns.rating'))
                ->formatStateUsing(fn (int $state): string => str_repeat('★', $state).str_repeat('☆', 5 - $state))
                ->tooltip(fn (Review $record): string => __('reviews.stars_of', ['rating' => $record->rating]))
                ->sortable(),
            TextColumn::make('body')->label(__('reviews.admin.columns.text'))->limit(80)->wrap()->placeholder('—'),
            ImageColumn::make('thumbs')
                ->label(__('reviews.admin.columns.photos'))
                ->state(fn (Review $record): array => $record->photos->pluck('thumb_path')->all())
                ->disk('public')
                ->stacked()
                ->limit(3),
            TextColumn::make('author_name')
                ->label(__('reviews.admin.columns.author'))
                ->url(fn (Review $record): ?string => $record->customer !== null && app(PermissionService::class)->allowsCurrent('customers.view')
                    ? CustomerResource::getUrl('view', ['record' => $record->customer])
                    : null),
            TextColumn::make('badges')
                ->label(__('reviews.admin.columns.badges'))
                ->badge()
                ->listWithLineBreaks()
                ->state(fn (Review $record): array => self::badges($record))
                ->placeholder('—'),
            TextColumn::make('status')
                ->label(__('reviews.admin.columns.status'))
                ->badge()
                ->formatStateUsing(fn (ReviewStatus $state): string => $state->label())
                ->color(fn (ReviewStatus $state): string => self::color($state)),
        ];
    }

    public static function color(ReviewStatus $status): string
    {
        return match ($status) {
            ReviewStatus::Pending => 'warning',
            ReviewStatus::Published => 'success',
            ReviewStatus::Rejected => 'danger',
            ReviewStatus::Hidden => 'gray',
        };
    }

    /**
     * @return list<string>
     */
    public static function badges(Review $record): array
    {
        return array_values(array_filter([
            $record->verified_purchase ? __('reviews.admin.badges.verified') : null,
            $record->customer_id === null ? __('reviews.admin.badges.guest') : null,
            ...array_map(fn (string $flag): string => ReviewFlag::from($flag)->label(), $record->flags ?? []),
            $record->reply !== null ? __('reviews.admin.badges.replied') : null,
        ]));
    }

    /**
     * @return list<SelectFilter|Filter>
     */
    private static function filters(): array
    {
        return [
            SelectFilter::make('status')->label(__('reviews.admin.filters.status'))->options(ReviewStatus::options()),
            SelectFilter::make('rating')->label(__('reviews.admin.filters.rating'))->options(['1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5']),
            SelectFilter::make('product_id')->label(__('reviews.admin.filters.product'))->relationship('product', 'name')->searchable(),
            SelectFilter::make('category_id')
                ->label(__('reviews.admin.filters.category'))
                ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->query(function (Builder $query, array $data): void {
                    if (filled($data['value'] ?? null)) {
                        ReviewQuery::category($query, (int) $data['value']);
                    }
                }),
            Filter::make('customer_id')
                ->schema([TextInput::make('value')->label(__('reviews.admin.filters.customer'))->numeric()])
                ->query(function (Builder $query, array $data): void {
                    if (is_numeric($data['value'] ?? null)) {
                        $query->where('reviews.customer_id', (int) $data['value']);
                    }
                }),
            ...array_map(fn (string $flag): Filter => Filter::make($flag)
                ->label(__('reviews.admin.filters.'.$flag))
                ->toggle()
                ->query(function (Builder $query) use ($flag): void {
                    ReviewQuery::flag($query, $flag);
                }), self::TOGGLES),
            Filter::make('period')
                ->schema([
                    DatePicker::make('from')->label(__('reviews.admin.filters.from')),
                    DatePicker::make('until')->label(__('reviews.admin.filters.until')),
                ])
                ->query(function (Builder $query, array $data): void {
                    ReviewQuery::apply($query, ['from' => $data['from'] ?? null, 'until' => $data['until'] ?? null]);
                }),
        ];
    }
}
