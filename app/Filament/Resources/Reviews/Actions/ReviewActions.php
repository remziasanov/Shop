<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reviews\Actions;

use App\Enums\ReviewStatus;
use App\Exceptions\ReviewException;
use App\Models\Review;
use App\Models\ReviewPhoto;
use App\Models\User;
use App\Services\Reviews\ReviewModeration;
use App\Services\Reviews\ReviewText;
use App\Settings\ReviewSettings;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The decisions on a review (RV-13, RV-14), shared by the list and the card. They only collect the input.
 */
final class ReviewActions
{
    public static function publish(): Action
    {
        return Action::make('publish')
            ->label(__('reviews.admin.actions.publish'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Review $record): bool => in_array($record->status, [ReviewStatus::Pending, ReviewStatus::Rejected], true) && Gate::allows('moderate', $record))
            ->action(fn (Review $record) => self::run(fn (ReviewModeration $moderation, User $actor) => $moderation->publish($record, $actor)));
    }

    public static function restore(): Action
    {
        return Action::make('restore')
            ->label(__('reviews.admin.actions.restore'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('success')
            ->visible(fn (Review $record): bool => $record->status === ReviewStatus::Hidden && Gate::allows('moderate', $record))
            ->action(fn (Review $record) => self::run(fn (ReviewModeration $moderation, User $actor) => $moderation->restore($record, $actor)));
    }

    public static function reject(): Action
    {
        return Action::make('reject')
            ->label(__('reviews.admin.actions.reject'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Review $record): bool => $record->status === ReviewStatus::Pending && Gate::allows('moderate', $record))
            ->schema(self::reasonFields())
            ->action(fn (Review $record, array $data) => self::run(
                fn (ReviewModeration $moderation, User $actor) => $moderation->reject($record, $actor, (string) $data['reason'], $data['comment'] ?? null),
            ));
    }

    public static function hide(): Action
    {
        return Action::make('hide')
            ->label(__('reviews.admin.actions.hide'))
            ->icon(Heroicon::OutlinedEyeSlash)
            ->color('warning')
            ->visible(fn (Review $record): bool => $record->status === ReviewStatus::Published && Gate::allows('moderate', $record))
            ->schema(self::reasonFields())
            ->action(fn (Review $record, array $data) => self::run(
                fn (ReviewModeration $moderation, User $actor) => $moderation->hide($record, $actor, (string) $data['reason'], $data['comment'] ?? null),
            ));
    }

    public static function reply(bool $publish = false): Action
    {
        return Action::make($publish ? 'reply_publish' : 'reply')
            ->label(__($publish ? 'reviews.admin.actions.reply_publish' : 'reviews.admin.actions.reply'))
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->visible(fn (Review $record): bool => Gate::allows('reply', $record)
                && (! $publish || ($record->status === ReviewStatus::Pending && Gate::allows('moderate', $record))))
            ->fillForm(fn (Review $record): array => ['reply' => $record->reply])
            ->schema([
                Textarea::make('reply')
                    ->label(__('reviews.admin.actions.reply_text'))
                    ->required()
                    ->maxLength(ReviewText::MAX_LENGTH)
                    ->rows(5),
            ])
            ->action(fn (Review $record, array $data) => self::run(
                fn (ReviewModeration $moderation, User $actor) => $moderation->reply($record, $actor, (string) $data['reply'], $publish),
            ));
    }

    public static function removeReply(): Action
    {
        return Action::make('remove_reply')
            ->label(__('reviews.admin.actions.remove_reply'))
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.reviews.remove_reply'))
            ->visible(fn (Review $record): bool => $record->reply !== null && Gate::allows('reply', $record))
            ->action(fn (Review $record) => self::run(fn (ReviewModeration $moderation, User $actor) => $moderation->removeReply($record, $actor)));
    }

    public static function deletePhoto(): Action
    {
        return Action::make('delete_photo')
            ->label(__('reviews.admin.actions.delete_photo'))
            ->icon(Heroicon::OutlinedPhoto)
            ->color('gray')
            ->modalDescription(__('help_actions.reviews.delete_photo'))
            ->visible(fn (Review $record): bool => $record->photos->isNotEmpty() && Gate::allows('moderate', $record))
            ->schema([
                Select::make('photo')
                    ->label(__('reviews.admin.actions.photo'))
                    ->options(fn (Review $record): array => $record->photos->values()->mapWithKeys(
                        fn (ReviewPhoto $photo, int $i): array => [$photo->id => __('reviews.admin.actions.photo').' '.($i + 1)],
                    )->all())
                    ->required()
                    ->native(false),
            ])
            ->action(function (Review $record, array $data): void {
                self::run(function (ReviewModeration $moderation, User $actor) use ($record, $data): void {
                    $moderation->deletePhoto($record, ReviewPhoto::query()->where('review_id', $record->id)->findOrFail((int) $data['photo']), $actor);
                });
                $record->unsetRelation('photos');
            });
    }

    public static function delete(): Action
    {
        return Action::make('delete_review')
            ->label(__('reviews.admin.actions.delete'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.reviews.delete'))
            ->visible(fn (Review $record): bool => Gate::allows('delete', $record))
            ->action(fn (Review $record) => self::run(fn (ReviewModeration $moderation, User $actor) => $moderation->delete($record, $actor)));
    }

    public static function bulkPublish(): BulkAction
    {
        return BulkAction::make('bulk_publish')
            ->label(__('reviews.admin.actions.bulk_publish'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (): bool => self::mayModerate())
            ->deselectRecordsAfterCompletion()
            ->action(fn (Collection $records) => self::run(function (ReviewModeration $moderation, User $actor) use ($records): void {
                /** @var Collection<int, Review> $records */
                self::bulkDone($moderation->bulkPublish($records, $actor));
            }, notify: false));
    }

    public static function bulkReject(): BulkAction
    {
        return BulkAction::make('bulk_reject')
            ->label(__('reviews.admin.actions.bulk_reject'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (): bool => self::mayModerate())
            ->schema(self::reasonFields())
            ->deselectRecordsAfterCompletion()
            ->action(fn (Collection $records, array $data) => self::run(function (ReviewModeration $moderation, User $actor) use ($records, $data): void {
                /** @var Collection<int, Review> $records */
                self::bulkDone($moderation->bulkReject($records, $actor, (string) $data['reason'], $data['comment'] ?? null));
            }, notify: false));
    }

    private static function mayModerate(): bool
    {
        return Gate::allows('moderate', new Review);
    }

    private static function bulkDone(int $count): void
    {
        Notification::make()->success()->title(__('reviews.admin.actions.bulk_done', ['count' => $count]))->send();
    }

    /**
     * @return list<Select|Textarea>
     */
    private static function reasonFields(): array
    {
        return [
            Select::make('reason')
                ->label(__('reviews.admin.actions.reason'))
                ->options(function (): array {
                    $reasons = app(ReviewSettings::class)->reject_reasons;

                    return array_combine($reasons, $reasons);
                })
                ->required()
                ->rule('max:'.ReviewModeration::REASON_MAX)
                ->native(false),
            Textarea::make('comment')
                ->label(__('reviews.admin.actions.comment'))
                ->maxLength(ReviewModeration::COMMENT_MAX)
                ->rows(2),
        ];
    }

    /**
     * @param  Closure(ReviewModeration, User): mixed  $decision
     */
    private static function run(Closure $decision, bool $notify = true): void
    {
        $actor = auth()->user();

        try {
            abort_unless($actor instanceof User, 403);
            $decision(app(ReviewModeration::class), $actor);
        } catch (ReviewException $e) {
            Notification::make()->danger()->title(__('reviews.admin.actions.failed'))->body($e->getMessage())->send();

            return;
        } catch (AuthorizationException) {
            abort(403);
        }

        if ($notify) {
            Notification::make()->success()->title(__('reviews.admin.actions.done'))->send();
        }
    }
}
