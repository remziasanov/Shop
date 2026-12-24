<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reviews\Schemas;

use App\Enums\ReviewStatus;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Reviews\Tables\ReviewsTable;
use App\Models\Review;
use App\Models\ReviewEvent;
use App\Models\ReviewPhoto;
use App\Services\Users\PermissionService;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The card of a review: what the author wrote (never editable), the decision, the reply and the journal.
 */
final class ReviewInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('reviews.admin.view.review'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('product.name')->label(__('reviews.admin.columns.product')),
                    TextEntry::make('rating')->label(__('reviews.admin.columns.rating'))
                        ->formatStateUsing(fn (int $state): string => str_repeat('★', $state).str_repeat('☆', 5 - $state)),
                    TextEntry::make('status')->label(__('reviews.admin.columns.status'))->badge()
                        ->formatStateUsing(fn (ReviewStatus $state): string => $state->label())
                        ->color(fn (ReviewStatus $state): string => ReviewsTable::color($state)),
                    TextEntry::make('author_name')->label(__('reviews.admin.columns.author')),
                    TextEntry::make('badges')->label(__('reviews.admin.columns.badges'))->badge()->placeholder('—')
                        ->state(fn (Review $record): array => ReviewsTable::badges($record)),
                    TextEntry::make('variant_label')->label(__('reviews.admin.view.variant'))->placeholder('—'),
                    TextEntry::make('order_id')->label(__('reviews.admin.view.order'))->placeholder('—')
                        ->visible(fn (): bool => app(PermissionService::class)->allowsCurrent('orders.view'))
                        ->formatStateUsing(fn (Review $record): ?string => $record->order?->number)
                        ->url(fn (Review $record): ?string => $record->order === null ? null : OrderResource::getUrl('view', ['record' => $record->order])),
                    TextEntry::make('created_at')->label(__('reviews.admin.columns.created_at'))->dateTime('d.m.Y H:i'),
                    TextEntry::make('published_at')->label(__('reviews.admin.view.published_at'))->dateTime('d.m.Y H:i')->placeholder('—'),
                    TextEntry::make('body')->label(__('reviews.admin.view.text'))->columnSpanFull()->placeholder(__('reviews.admin.view.no_text'))
                        ->extraAttributes(['style' => 'white-space: pre-line']),
                    ImageEntry::make('photos')->hiddenLabel()->columnSpanFull()
                        ->state(fn (Review $record): array => $record->photos->map(fn (ReviewPhoto $photo): string => $photo->path)->all())
                        ->disk('public')
                        ->imageHeight(160)
                        ->visible(fn (Review $record): bool => $record->photos->isNotEmpty()),
                ]),
            Section::make(__('reviews.admin.view.moderation'))
                ->columns(['default' => 1, 'md' => 3])
                ->visible(fn (Review $record): bool => $record->moderated_at !== null)
                ->schema([
                    TextEntry::make('moderatedBy.name')->label(__('reviews.admin.view.moderator'))->placeholder('—'),
                    TextEntry::make('reject_reason')->label(__('reviews.admin.view.reject_reason'))->placeholder('—'),
                    TextEntry::make('reject_comment')->label(__('reviews.admin.view.reject_comment'))->placeholder('—'),
                ]),
            Section::make(__('reviews.admin.view.reply'))
                ->visible(fn (Review $record): bool => $record->reply !== null)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('reply')->hiddenLabel()->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-line']),
                    TextEntry::make('repliedBy.name')->label(__('reviews.admin.view.reply_by'))->placeholder('—'),
                    TextEntry::make('replied_at')->label(__('reviews.admin.view.when'))->dateTime('d.m.Y H:i'),
                ]),
            Section::make(__('reviews.admin.view.history'))
                ->schema([
                    RepeatableEntry::make('events')->hiddenLabel()->columns(['default' => 1, 'md' => 4])->schema([
                        TextEntry::make('created_at')->label(__('reviews.admin.view.when'))->dateTime('d.m.Y H:i'),
                        TextEntry::make('action')->label(__('reviews.admin.view.event'))->formatStateUsing(fn (ReviewEvent $record): string => $record->action->label()),
                        TextEntry::make('user.name')->label(__('reviews.admin.view.who'))->placeholder('—'),
                        TextEntry::make('reason')->label(__('reviews.admin.actions.reason'))->placeholder('—'),
                    ]),
                ]),
        ]);
    }
}
