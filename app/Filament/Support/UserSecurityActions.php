<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\StaffAccessException;
use App\Models\User;
use App\Services\Users\EscalationGuard;
use App\Services\Users\PermissionService;
use App\Services\Users\StaffCodeLimit;
use App\Services\Users\StaffLoginLockout;
use App\Services\Users\StaffSessions;
use App\Services\Users\StaffTwoFactor;
use App\Settings\SecuritySettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Actions on another staff member's sign-in (TF-14, LJ-10, LJ-13): in the list and the card of users. The rights, the
 * escalation rule and the code are checked again in the services; a hidden action cannot be mounted.
 */
final class UserSecurityActions
{
    /**
     * @return list<Action>
     */
    public static function make(): array
    {
        return [self::reset(), self::endSessions(), self::unlock()];
    }

    private static function reset(): Action
    {
        return Action::make('resetTwoFactor')
            ->label(__('security.users.reset'))
            ->icon(Heroicon::OutlinedKey)
            ->color('warning')
            ->modalDescription(__('security.users.reset_hint'))
            ->visible(fn (User $record): bool => app(StaffTwoFactor::class)->featureOn()
                && self::may('users.reset_two_factor', $record)
                && ($record->getAttributes()['app_authentication_secret'] ?? null) !== null)
            ->schema([
                Textarea::make('reason')->label(__('security.sessions.reason'))->required()->maxLength(255),
                TextInput::make('code')->label(__('security.users.your_code'))->required()->password()->autocomplete('one-time-code'),
            ])
            ->action(function (User $record, array $data): void {
                self::run(function () use ($record, $data): void {
                    app(StaffTwoFactor::class)->resetByStaff(self::actor(), $record, (string) $data['reason'], (string) $data['code']);
                }, 'security.users.reset_done', 'code');
            })
            ->rateLimit(5);
    }

    private static function endSessions(): Action
    {
        return Action::make('endSessions')
            ->label(__('security.users.end_sessions'))
            ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
            ->color('gray')
            ->modalDescription(__('help_actions.users.end_sessions'))
            ->visible(function (User $record): bool {
                $settings = app(SecuritySettings::class);

                return ($settings->two_factor_enabled || $settings->sign_in_journal_seen) && self::may('staff_sign_ins.manage', $record);
            })
            ->schema([Textarea::make('reason')->label(__('security.sessions.reason'))->required()->maxLength(255)])
            ->action(function (User $record, array $data): void {
                self::run(function () use ($record, $data): void {
                    app(StaffSessions::class)->endByStaff(self::actor(), $record, (string) $data['reason']);
                }, 'security.sessions.ended_user', 'reason');
            });
    }

    private static function unlock(): Action
    {
        return Action::make('unlockSignIn')
            ->label(__('security.journal.unlock'))
            ->icon(Heroicon::OutlinedLockOpen)
            ->requiresConfirmation()
            // Also for the hourly limit of wrong codes (TF-05), which works without the lockout.
            ->visible(fn (User $record): bool => (app(StaffLoginLockout::class)->isLocked($record)
                || (app(StaffTwoFactor::class)->featureOn() && app(StaffCodeLimit::class)->reached($record)))
                && self::may('staff_sign_ins.manage', $record))
            ->action(function (User $record): void {
                self::run(fn () => app(StaffLoginLockout::class)->unlock(self::actor(), $record), 'security.journal.unlocked');
            });
    }

    private static function may(string $permission, User $record): bool
    {
        $actor = auth()->user();

        return $actor instanceof User
            && ! $actor->is($record)
            && app(PermissionService::class)->allows($actor, $permission)
            && app(EscalationGuard::class)->canManageUser($actor, $record);
    }

    private static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /**
     * @param  string|null  $field  the field of the window that shows a refusal; null without a window
     */
    private static function run(\Closure $callback, string $success, ?string $field = null): void
    {
        try {
            $callback();
        } catch (AuthorizationException) {
            abort(403);
        } catch (StaffAccessException $e) {
            if ($field !== null) {
                throw ValidationException::withMessages(['mountedActions.0.data.'.$field => $e->getMessage()]);
            }

            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title(__($success))->send();
    }
}
