<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\User;
use App\Services\Users\StaffAppAuthentication;
use App\Services\Users\StaffTwoFactor;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\MultiFactor\App\Actions\DisableAppAuthenticationAction;
use Filament\Auth\MultiFactor\App\Actions\SetUpAppAuthenticationAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The actions of the «Безопасность входа» page (TF-04, TF-10). Set up and disable are the actions of Filament; new
 * recovery codes need the password and a code, and the device replacement is our own: the old secret keeps working
 * until the new one is confirmed. Every check is repeated on the server, hidden actions cannot be mounted.
 */
final class TwoFactorActions
{
    /**
     * @return list<Action>
     */
    public static function make(): array
    {
        $provider = self::provider();

        return [
            SetUpAppAuthenticationAction::make($provider)
                ->visible(fn (): bool => self::featureOn() && ! self::configured()),
            self::regenerate($provider),
            self::replace($provider),
            DisableAppAuthenticationAction::make($provider)
                ->visible(fn (): bool => self::featureOn() && self::configured() && ! app(StaffTwoFactor::class)->isRequiredFor(self::user())),
        ];
    }

    private static function provider(): StaffAppAuthentication
    {
        $provider = Filament::getMultiFactorAuthenticationProviders()['app'] ?? null;
        abort_unless($provider instanceof StaffAppAuthentication, 500);

        return $provider;
    }

    private static function featureOn(): bool
    {
        return app(StaffTwoFactor::class)->featureOn();
    }

    private static function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private static function configured(): bool
    {
        return app(StaffTwoFactor::class)->isConfigured(self::user());
    }

    private static function passwordInput(): TextInput
    {
        return TextInput::make('password')
            ->label(__('security.fields.password'))
            ->password()
            ->rule('bail')
            ->string()
            ->currentPassword(guard: Filament::getAuthGuard())
            ->required()
            ->dehydrated(false);
    }

    private static function regenerate(StaffAppAuthentication $provider): Action
    {
        return Action::make('regenerateRecoveryCodes')
            ->label(__('security.actions.regenerate'))
            ->color('gray')
            ->modalDescription(__('help_actions.users.recovery_codes'))
            ->modalWidth(Width::Medium)
            ->visible(fn (): bool => self::featureOn() && self::configured())
            ->schema([
                self::passwordInput(),
                OneTimeCodeInput::make('code')
                    ->label(__('security.fields.code'))
                    ->required(),
            ])
            // The codes are shown once, in a window of their own.
            ->registerModalActions([self::showCodes()])
            ->action(function (array $data, Schema $schema, HasActions $livewire) use ($provider): void {
                if (! $provider->verifyCode((string) $data['code'], shouldPreventCodeReuse: true)) {
                    self::fail($schema, 'code', 'security.errors.invalid_code');
                }

                $codes = $provider->generateRecoveryCodes();
                $user = self::user();
                $provider->saveRecoveryCodes($user, $codes);
                app(StaffTwoFactor::class)->recoveryCodesRegenerated($user);

                $livewire->mountAction('showNewCodes', arguments: ['codes' => $codes]);
            })
            ->rateLimit(5);
    }

    private static function showCodes(): Action
    {
        return Action::make('showNewCodes')
            ->label(__('security.actions.new_codes'))
            ->cancelParentActions()
            ->modalHeading(__('security.actions.new_codes'))
            ->modalDescription(__('security.codes.save_now'))
            ->schema(fn (array $arguments): array => [self::codeList((array) ($arguments['codes'] ?? []))])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('security.actions.close'))
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false);
    }

    private static function replace(StaffAppAuthentication $provider): Action
    {
        return Action::make('replaceAppAuthentication')
            ->label(__('security.actions.replace'))
            ->color('gray')
            ->modalWidth(Width::Large)
            ->closeModalByClickingAway(false)
            ->modalHeading(__('security.replace.heading'))
            ->modalDescription(__('security.replace.description'))
            ->visible(fn (): bool => self::featureOn() && self::configured())
            ->mountUsing(function (HasActions $livewire, Schema $schema) use ($provider): void {
                $schema->fill();

                // The new secret never reaches the database before it is confirmed; it travels encrypted and is bound
                // to the person it was made for.
                $livewire->mergeMountedActionArguments(['encrypted' => encrypt([
                    'secret' => $provider->generateSecret(),
                    'recoveryCodes' => $provider->generateRecoveryCodes(),
                    'userKey' => Filament::getUserScopedAuthIdentifier(),
                ])]);
            })
            ->schema(fn (Action $action): array => [
                self::passwordInput(),
                OneTimeCodeInput::make('code')
                    ->label(__('security.replace.old_code'))
                    ->requiredWithout('recoveryCode'),
                TextInput::make('recoveryCode')
                    ->label(__('security.replace.old_recovery_code'))
                    ->password()
                    ->autocomplete('off'),
                Text::make(__('security.replace.scan')),
                Image::make(
                    url: fn (): string => $provider->generateQrCodeDataUri(self::pending($action)['secret']),
                    alt: __('security.replace.qr_alt'),
                )->imageHeight('12rem')->alignCenter(),
                Text::make(fn (): string => self::pending($action)['secret'])->fontFamily(FontFamily::Mono)->copyable(),
                Text::make(__('security.codes.save_before_confirm'))->color('warning'),
                self::codeList(fn (): array => self::pending($action)['recoveryCodes']),
                OneTimeCodeInput::make('newCode')
                    ->label(__('security.replace.new_code'))
                    ->required(),
            ])
            ->action(function (array $arguments, array $data, Schema $schema) use ($provider): void {
                $user = self::user();
                $pending = decrypt((string) $arguments['encrypted']);

                if ($pending['userKey'] !== Filament::getUserScopedAuthIdentifier($user)) {
                    return;
                }

                // The new code is checked first: a wrong one must not spend a recovery code of the old device.
                if (! $provider->verifyCode((string) $data['newCode'], $pending['secret'])) {
                    self::fail($schema, 'newCode', 'security.errors.invalid_code');
                }

                self::assertCurrentDevice($provider, $schema, (string) ($data['code'] ?? ''), (string) ($data['recoveryCode'] ?? ''));

                if (! $provider->verifyCode((string) $data['newCode'], $pending['secret'], shouldPreventCodeReuse: true)) {
                    self::fail($schema, 'newCode', 'security.errors.invalid_code');
                }

                DB::transaction(function () use ($provider, $user, $pending): void {
                    $provider->saveSecret($user, $pending['secret']);
                    $provider->saveRecoveryCodes($user, $pending['recoveryCodes']);
                });

                Notification::make()->success()->title(__('security.replace.done'))->send();
            })
            ->databaseTransaction(false)
            ->rateLimit(5);
    }

    /**
     * @return array{secret: string, recoveryCodes: list<string>, userKey: string}
     */
    private static function pending(Action $action): array
    {
        $encrypted = $action->getArguments()['encrypted'] ?? null;

        // The schema may be built without a mounted window.
        return is_string($encrypted) ? decrypt($encrypted) : ['secret' => '', 'recoveryCodes' => [], 'userKey' => ''];
    }

    private static function assertCurrentDevice(StaffAppAuthentication $provider, Schema $schema, #[SensitiveParameter] string $code, #[SensitiveParameter] string $recoveryCode): void
    {
        if ($recoveryCode !== '') {
            if (! $provider->verifyRecoveryCode($recoveryCode)) {
                self::fail($schema, 'recoveryCode', 'security.errors.invalid_code');
            }

            return;
        }

        if ($code === '' || ! $provider->verifyCode($code, shouldPreventCodeReuse: true)) {
            self::fail($schema, 'code', 'security.errors.invalid_code');
        }
    }

    /**
     * @param  array<int, string>|\Closure  $codes
     */
    private static function codeList(array|\Closure $codes): UnorderedList
    {
        return UnorderedList::make(fn (UnorderedList $component): array => array_map(
            fn (string $code): Component => Text::make($code)->fontFamily(FontFamily::Mono),
            $codes instanceof \Closure ? $component->evaluate($codes) : $codes,
        ));
    }

    private static function fail(Schema $schema, string $field, string $message): never
    {
        throw ValidationException::withMessages([
            $schema->getComponent($field)?->getStatePath() ?? $field => __($message),
        ]);
    }
}
