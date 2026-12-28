<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\TwoFactorActions;
use App\Http\Middleware\PrivateAccountPage;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Services\Users\StaffGate;
use App\Services\Users\StaffSessions;
use App\Services\Users\StaffSignInJournal;
use App\Services\Users\StaffTwoFactor;
use App\Settings\SecuritySettings;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

/**
 * «Безопасность входа» (TF-04): the staff member's own second step, recent sign-ins (LJ-06) and «Завершить все
 * сеансы» (LJ-13). Open to every signed-in staff member while the second step or the journal is on. It is the only
 * page a staff member with an overdue setup can open (TF-08). Never cached.
 */
class MySecurity extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'my-security';

    protected static string|array $routeMiddleware = PrivateAccountPage::class;

    protected string $view = 'filament.pages.my-security';

    public static function canAccess(): bool
    {
        if (! auth()->user() instanceof User) {
            return false;
        }

        $settings = app(SecuritySettings::class);

        return $settings->two_factor_enabled || $settings->sign_in_journal_enabled;
    }

    public function getTitle(): string
    {
        return __('security.page.title');
    }

    public function twoFactorOn(): bool
    {
        return app(SecuritySettings::class)->two_factor_enabled;
    }

    /**
     * «Настроен 12.01.2027», «Не настроен» or «Обязателен: осталось 5 дней».
     */
    public function state(): string
    {
        $twoFactor = app(StaffTwoFactor::class);
        $user = $this->user();

        if ($twoFactor->isConfigured($user)) {
            return $user->two_factor_confirmed_at === null
                ? __('security.state.configured')
                : __('security.state.configured_at', ['date' => $user->two_factor_confirmed_at->format('d.m.Y')]);
        }

        return match ($twoFactor->gate($user)) {
            StaffGate::Grace => __('security.state.grace', ['days' => $twoFactor->graceDaysLeft($user)]),
            StaffGate::SetupOnly => __('security.state.required_now'),
            StaffGate::Open => __('security.state.not_configured'),
        };
    }

    /**
     * @return Collection<int, StaffSignIn>
     */
    public function recentSignIns(): Collection
    {
        if (! app(SecuritySettings::class)->sign_in_journal_enabled) {
            return collect();
        }

        return StaffSignIn::query()->where('user_id', $this->user()->id)->orderByDesc('id')->limit(20)->get();
    }

    public function currentSignInId(): ?int
    {
        $id = session(StaffSignInJournal::SESSION_KEY);

        return $id === null ? null : (int) $id;
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            ...TwoFactorActions::make(),
            Action::make('endSessions')
                ->label(__('security.sessions.end_all'))
                ->color('danger')
                ->modalDescription(__('security.sessions.own_hint'))
                ->schema([
                    TextInput::make('password')
                        ->label(__('security.fields.password'))
                        ->password()
                        ->required()
                        ->rule('bail')
                        ->string()
                        ->currentPassword(guard: Filament::getAuthGuard())
                        ->dehydrated(false),
                ])
                ->action(function (): void {
                    app(StaffSessions::class)->endOwn($this->user(), request()->session());
                    Notification::make()->success()->title(__('security.sessions.ended'))->send();
                })
                ->rateLimit(5),
        ];
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
