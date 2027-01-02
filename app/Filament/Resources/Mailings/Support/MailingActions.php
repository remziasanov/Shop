<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Support;

use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Exceptions\MailingException;
use App\Filament\Resources\Mailings\MailingResource;
use App\Models\Mailing;
use App\Models\User;
use App\Services\Marketing\Mailings\MailingRecipients;
use App\Services\Marketing\Mailings\MailingSaver;
use App\Services\Marketing\Mailings\MailingService;
use App\Services\Marketing\Mailings\MailingTester;
use App\Services\Notifications\MailDeliveryException;
use App\Settings\ReengagementSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The actions of a mailing (ML-16, ML-20, ML-22). The services repeat every check.
 */
final class MailingActions
{
    public static function start(): Action
    {
        return Action::make('start')
            ->label(__('mailings.actions.start'))
            ->icon('heroicon-o-paper-airplane')
            ->visible(fn (Mailing $record): bool => $record->status === MailingStatus::Draft && self::may('mailings.send'))
            ->modalHeading(__('mailings.actions.start'))
            ->modalDescription(__('help_actions.marketing.mailing_start'))
            ->modalContent(function (Mailing $record): View {
                $service = app(MailingService::class);
                $summary = app(MailingRecipients::class)->summaryOnce($record);
                $settings = app(ReengagementSettings::class);

                return view('filament.mailings.start', [
                    'summary' => $summary,
                    'estimate' => $service->estimate($summary['channels'][MarketingChannel::Email->value] ?? 0, $service->sendingFrom($record)),
                    'perHour' => $settings->email_per_hour,
                    'perDay' => $settings->email_per_day,
                    'problems' => $service->startProblems($record),
                    'warnings' => $service->warnings($record, $summary),
                ]);
            })
            ->schema([
                Checkbox::make('tested')->label(__('mailings.fields.tested'))->accepted()
                    ->disabled(fn (Mailing $record): bool => $record->test_sent_at === null)
                    ->helperText(fn (Mailing $record): string => $record->test_sent_at === null ? __('mailings.errors.no_test') : ''),
            ])
            ->modalSubmitActionLabel(__('mailings.actions.start_confirm'))
            ->action(function (Mailing $record, array $data): void {
                self::guarded(function (User $actor) use ($record, $data): void {
                    app(MailingService::class)->start($actor, $record, (bool) ($data['tested'] ?? false));
                    self::done('mailings.notifications.started');
                });
            });
    }

    public static function test(): Action
    {
        return Action::make('test')
            ->label(__('mailings.actions.test'))
            ->color('gray')
            ->visible(fn (Mailing $record): bool => $record->status === MailingStatus::Draft && self::may('mailings.update'))
            ->action(function (Mailing $record): void {
                self::guarded(function (User $actor) use ($record): void {
                    try {
                        $sent = app(MailingTester::class)->send($actor, $record);
                    } catch (AuthorizationException|MailingException $e) {
                        throw $e;
                    } catch (Throwable $e) {
                        report(MailDeliveryException::sanitize($e, anyAddress: true));
                        Notification::make()->danger()->title(__('mailings.notifications.test_failed'))->send();

                        return;
                    }

                    self::done($sent['telegram'] ? 'mailings.notifications.test_sent_both' : 'mailings.notifications.test_sent');
                });
            });
    }

    public static function preview(): Action
    {
        return Action::make('preview')
            ->label(__('mailings.actions.preview'))
            ->color('gray')
            ->modalWidth('4xl')
            ->modalSubmitAction(false)
            ->modalContent(fn (?Mailing $record, $livewire): View => self::previewView($record, $livewire));
    }

    public static function pause(): Action
    {
        return self::transition('pause', 'warning', fn (Mailing $record): bool => $record->status === MailingStatus::Sending, false);
    }

    public static function resume(): Action
    {
        return self::transition('resume', 'success', fn (Mailing $record): bool => $record->status === MailingStatus::Paused, false);
    }

    public static function cancel(): Action
    {
        return self::transition('cancel', 'danger', fn (Mailing $record): bool => in_array($record->status, [MailingStatus::Preparing, MailingStatus::Sending, MailingStatus::Paused], true), true);
    }

    public static function copy(): Action
    {
        return Action::make('copy')
            ->label(__('mailings.actions.copy'))
            ->color('gray')
            ->visible(fn (): bool => self::may('mailings.create'))
            ->action(function (Action $action, Mailing $record): void {
                self::guarded(function (User $actor) use ($action, $record): void {
                    $copy = app(MailingService::class)->copy($actor, $record);
                    self::done('mailings.notifications.copied');
                    $action->redirect(MailingResource::getUrl('edit', ['record' => $copy]));
                });
            });
    }

    public static function delete(): Action
    {
        return Action::make('delete')
            ->label(__('mailings.actions.delete'))
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.marketing.mailing_delete'))
            ->visible(fn (Mailing $record): bool => $record->status === MailingStatus::Draft && self::may('mailings.delete'))
            ->action(function (Action $action, Mailing $record): void {
                self::guarded(function (User $actor) use ($action, $record): void {
                    app(MailingService::class)->delete($actor, $record);
                    self::done('mailings.notifications.deleted');
                    $action->redirect(MailingResource::getUrl('index'));
                });
            });
    }

    public static function may(string $permission): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(MailingService::class)->allows($user, $permission);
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
        } catch (MailingException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        } catch (AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage() !== '' && $e->getMessage() !== 'This action is unauthorized.' ? $e->getMessage() : __('mailings.notifications.forbidden'))->send();
        }
    }

    private static function transition(string $name, string $color, \Closure $available, bool $confirm): Action
    {
        $action = Action::make($name)
            ->label(__('mailings.actions.'.$name))
            ->color($color)
            ->visible(fn (Mailing $record): bool => $available($record) && self::may('mailings.send'))
            ->action(function (Mailing $record) use ($name): void {
                self::guarded(function (User $actor) use ($record, $name): void {
                    app(MailingService::class)->{$name}($actor, $record);
                    self::done('mailings.notifications.'.$name);
                });
            });

        return $confirm ? $action->requiresConfirmation()->modalDescription(__('mailings.hints.cancel')) : $action;
    }

    private static function done(string $key): void
    {
        Notification::make()->success()->title(__($key))->send();
    }

    /**
     * ML-15: the letter and the Telegram message of the form (or the saved record) for a demonstration customer.
     */
    private static function previewView(?Mailing $record, object $livewire): View
    {
        abort_unless(self::may('mailings.view'), 403);
        $errors = [];
        $html = null;
        $subject = '';
        $telegram = null;

        try {
            $saver = app(MailingSaver::class);
            $mailing = property_exists($livewire, 'data') && is_array($livewire->data) && $livewire->data !== []
                ? $saver->draft($livewire->data)
                : $record;

            if ($mailing !== null) {
                // Name and code do not show; what matters is the content.
                $errors = array_values(array_diff_key($saver->problems($mailing, complete: false), ['name' => true, 'code' => true]));

                if ($errors === []) {
                    $tester = app(MailingTester::class);

                    if (in_array(MarketingChannel::Email->value, $mailing->channels, true)) {
                        $mail = $tester->mail($mailing);
                        $html = $mail->render();
                        $subject = (string) $mail->envelope()->subject;
                    }

                    if (in_array(MarketingChannel::Telegram->value, $mailing->channels, true)) {
                        $telegram = $tester->telegramText($mailing);
                    }
                }
            }
        } catch (ValidationException $e) {
            $errors = array_merge(...array_values($e->errors()));
        }

        return view('filament.mailings.preview', compact('errors', 'html', 'subject', 'telegram'));
    }
}
