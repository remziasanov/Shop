<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Support;

use App\Enums\ExportType;
use App\Enums\SegmentBuildStart;
use App\Exceptions\SegmentException;
use App\Filament\Resources\CustomerSegments\CustomerSegmentResource;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Models\CustomerSegment;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Segments\SegmentService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The actions of a segment card (SG-06, SG-09, SG-13). The services repeat every check.
 */
final class SegmentActions
{
    public static function rebuild(): Action
    {
        return Action::make('rebuild')
            ->label(__('segments.actions.rebuild'))
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (): bool => self::may('segments.update'))
            ->action(function (CustomerSegment $record): void {
                self::guarded(function (User $actor) use ($record): void {
                    $result = app(SegmentService::class)->rebuild($actor, $record);
                    Notification::make()
                        ->{$result === SegmentBuildStart::Broken ? 'danger' : 'success'}()
                        ->title(__('segments.build.'.$result->value))
                        ->send();
                });
            });
    }

    public static function export(): Action
    {
        return Action::make('export')
            ->label(__('segments.actions.export'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->tooltip(__('segments.export.warning'))
            ->requiresConfirmation()
            ->modalDescription(__('segments.export.warning'))
            ->visible(fn (): bool => ($user = auth()->user()) instanceof User && app(ExportManager::class)->mayExportSegment($user))
            ->action(function (CustomerSegment $record): void {
                self::guarded(fn (User $actor) => ListExports::start(['segment_id' => $record->id], $actor, ExportType::SegmentCustomers));
            });
    }

    public static function delete(): Action
    {
        return Action::make('delete')
            ->label(__('segments.actions.delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.customers.segment_delete'))
            ->visible(fn (): bool => self::may('segments.delete'))
            ->action(function (Action $action, CustomerSegment $record): void {
                self::guarded(function (User $actor) use ($action, $record): void {
                    try {
                        app(SegmentService::class)->delete($actor, $record);
                    } catch (SegmentException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }

                    Notification::make()->success()->title(__('segments.notifications.deleted'))->send();
                    $action->redirect(CustomerSegmentResource::getUrl('index'));
                });
            });
    }

    public static function may(string $permission): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(SegmentService::class)->allows($user, $permission);
    }

    /**
     * @param  callable(User): mixed  $callback
     */
    public static function guarded(callable $callback): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            $callback($actor);
        } catch (AuthorizationException) {
            Notification::make()->danger()->title(__('segments.notifications.forbidden'))->send();
        }
    }
}
