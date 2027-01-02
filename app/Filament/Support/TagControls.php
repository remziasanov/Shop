<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\TagKind;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Services\Tags\TagFeatures;
use App\Services\Tags\Tags;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * AR-02: the column, filter, card field and bulk action of the tags of requests and customers. All of them are hidden
 * while tags are off (AR-01), and every change goes through {@see Tags}.
 */
final class TagControls
{
    public static function enabled(): bool
    {
        return app(TagFeatures::class)->enabled();
    }

    public static function column(): TextColumn
    {
        return TextColumn::make('tag_list')
            ->label(__('automation.tags.column'))
            ->badge()
            ->state(fn (Order|Customer $record): array => $record->tags->map(fn (Tag $tag): string => $tag->name)->all())
            ->color(fn (string $state, Order|Customer $record): string => $record->tags->firstWhere('name', $state)->tone->value ?? 'gray')
            ->placeholder('—')
            ->toggleable()
            ->visible(fn (): bool => self::enabled());
    }

    public static function filter(TagKind $kind): SelectFilter
    {
        return SelectFilter::make('tags')
            ->label(__('automation.tags.filter'))
            ->multiple()
            ->options(fn (): array => app(Tags::class)->options($kind))
            ->visible(fn (): bool => self::enabled());
    }

    public static function bulkAction(TagKind $kind): BulkAction
    {
        return BulkAction::make('tags')
            ->label(__('automation.tags.bulk'))
            ->icon(Heroicon::OutlinedTag)
            ->visible(fn (): bool => self::may($kind))
            ->schema([
                Select::make('operation')
                    ->label(__('automation.tags.operation'))
                    ->options(['put' => __('automation.tags.put'), 'remove' => __('automation.tags.remove')])
                    ->default('put')
                    ->selectablePlaceholder(false)
                    ->required(),
                Select::make('tag_ids')
                    ->label(__('automation.tags.field'))
                    ->multiple()
                    ->helperText(__('automation.hints.tag_ids'))
                    ->options(fn (): array => app(Tags::class)->options($kind))
                    ->required(),
            ])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data) use ($kind): void {
                $count = app(Tags::class)->apply(
                    self::actor(),
                    $kind,
                    array_map(intval(...), $records->modelKeys()),
                    array_map(intval(...), (array) $data['tag_ids']),
                    $data['operation'] !== 'remove',
                );
                Notification::make()->success()->title(__('automation.tags.done', ['count' => $count]))->send();
            });
    }

    /** The field of the card: a badge list. */
    public static function entry(): TextEntry
    {
        return TextEntry::make('tag_list')
            ->label(__('automation.tags.field'))
            ->badge()
            ->state(fn (Order|Customer $record): array => $record->tags->map(fn (Tag $tag): string => $tag->name)->all())
            ->color(fn (string $state, Order|Customer $record): string => $record->tags->firstWhere('name', $state)->tone->value ?? 'gray')
            ->placeholder('—')
            ->visible(fn (): bool => self::enabled());
    }

    public static function cardAction(TagKind $kind): Action
    {
        return Action::make('tags')
            ->label(__('automation.tags.edit'))
            ->icon(Heroicon::OutlinedTag)
            ->color('gray')
            ->visible(fn (): bool => self::may($kind))
            ->fillForm(fn (Order|Customer $record): array => ['tag_ids' => $record->tags()->pluck('tags.id')->all()])
            ->schema([
                Select::make('tag_ids')
                    ->label(__('automation.tags.field'))
                    ->multiple()
                    ->helperText(__('automation.hints.tag_ids'))
                    ->options(fn (): array => app(Tags::class)->options($kind)),
            ])
            ->action(function (Order|Customer $record, array $data): void {
                app(Tags::class)->set(self::actor(), $record, array_map(intval(...), (array) ($data['tag_ids'] ?? [])));
                $record->unsetRelation('tags');
                Notification::make()->success()->title(__('automation.tags.saved'))->send();
            });
    }

    private static function may(TagKind $kind): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(Tags::class)->mayChange($user, $kind);
    }

    private static function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
