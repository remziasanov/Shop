<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\SignInIpMode;
use App\Enums\StaffTwoFactorScope;
use App\Exceptions\StaffAccessException;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Support\FeatureStatus;
use App\Models\User;
use App\Services\Users\SecuritySettingsWriter;
use App\Services\Users\TwoFactorOverview;
use App\Settings\SecuritySettings;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * Settings → «Безопасность» (NF-163): the second step of the staff sign-in and the journal with the lockout. All checks
 * are in {@see SecuritySettingsWriter}; the page only collects the values and a code of the person saving.
 */
class ManageSecuritySettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    protected static string $settings = SecuritySettings::class;

    protected static string $translationKey = 'security';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 88;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('security')->persistTabInQueryString()->tabs([
                Tab::make(__('security.tabs.two_factor'))->schema([
                    FeatureStatus::make('two_factor'),
                    Text::make(fn (): string => $this->overview()),
                    Text::make(__('security.checklist'))->color('warning'),
                    Toggle::make('two_factor_enabled')->label(__('security.settings.two_factor_enabled'))->helperText(__('security.settings.two_factor_hint')),
                    Select::make('two_factor_required_for')
                        ->label(__('security.settings.required_for'))
                        ->helperText(__('security.hints.two_factor_required_for'))
                        ->options(array_combine(array_column(StaffTwoFactorScope::cases(), 'value'), array_map(fn (StaffTwoFactorScope $s): string => $s->label(), StaffTwoFactorScope::cases())))
                        ->selectablePlaceholder(false)
                        ->required(),
                    TextInput::make('two_factor_grace_days')->label(__('security.settings.grace_days'))->integer()->minValue(0)->maxValue(30)->required(),
                    TextInput::make('remember_days')->label(__('security.settings.remember_days'))->helperText(__('security.settings.remember_hint'))->integer()->minValue(0)->maxValue(30)->required(),
                ]),
                Tab::make(__('security.tabs.journal'))->schema([
                    FeatureStatus::make(['sign_in_journal', 'lockout']),
                    Toggle::make('sign_in_journal_enabled')->label(__('security.settings.journal_enabled'))->helperText(__('security.settings.journal_hint')),
                    Select::make('sign_in_ip_mode')
                        ->label(__('security.settings.ip_mode'))
                        ->helperText(__('security.hints.sign_in_ip_mode'))
                        ->options(array_combine(array_column(SignInIpMode::cases(), 'value'), array_map(fn (SignInIpMode $m): string => $m->label(), SignInIpMode::cases())))
                        ->selectablePlaceholder(false)
                        ->required(),
                    TextInput::make('sign_in_retention_days')->label(__('security.settings.retention_days'))->integer()->minValue(30)->maxValue(365)->required(),
                    Toggle::make('new_device_notice')->label(__('security.settings.new_device_notice'))->helperText(__('security.settings.new_device_hint')),
                    Toggle::make('lockout_enabled')->label(__('security.settings.lockout_enabled'))->helperText(__('security.hints.lockout_enabled')),
                    TextInput::make('lockout_attempts')->label(__('security.settings.lockout_attempts'))->integer()->minValue(5)->maxValue(50)->required(),
                    TextInput::make('lockout_minutes')->label(__('security.settings.lockout_minutes'))->integer()->minValue(5)->maxValue(120)->required(),
                    Toggle::make('lockout_by_network')->label(__('security.settings.lockout_by_network'))->helperText(__('security.settings.lockout_by_network_hint')),
                    Toggle::make('lockout_changes_need_code')->label(__('security.settings.changes_need_code'))->helperText(__('security.settings.changes_need_code_hint')),
                ]),
            ]),
            TextInput::make('confirmation_code')
                ->label(__('security.settings.confirmation_code'))
                ->helperText(__('security.settings.confirmation_hint'))
                ->password()
                ->autocomplete('one-time-code'),
        ])->columns(1);
    }

    private function overview(): string
    {
        $data = app(TwoFactorOverview::class)->get();
        $lines = [__('security.overview.configured', ['count' => $data['configured']])];

        if ($data['required_missing'] !== []) {
            $lines[] = __('security.overview.missing', ['list' => implode(', ', array_map(
                fn (array $row): string => $row['days'] === null ? $row['name'] : $row['name'].' ('.__('security.overview.days', ['days' => $row['days']]).')',
                $data['required_missing'],
            ))]);
        }

        if ($data['unreadable'] > 0) {
            $lines[] = __('security.doctor.unreadable', ['count' => $data['unreadable']]);
        }

        return implode(' ', $lines);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        foreach (['two_factor_required_for', 'sign_in_ip_mode'] as $name) {
            if (($data[$name] ?? null) instanceof BackedEnum) {
                $data[$name] = $data[$name]->value;
            }
        }

        return $data;
    }

    /**
     * Saving goes through the writer: a change that weakens the protection is refused there without a code.
     */
    public function save(): void
    {
        if (! $this->canEdit()) {
            abort(403);
        }

        $data = $this->form->getState();
        $code = $data['confirmation_code'] ?? null;
        unset($data['confirmation_code']);
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            app(SecuritySettingsWriter::class)->save($actor, $data, is_string($code) ? $code : null);
        } catch (StaffAccessException $e) {
            throw ValidationException::withMessages(['data.confirmation_code' => $e->getMessage()]);
        }

        $this->data['confirmation_code'] = null;
        Notification::make()->success()->title((string) $this->getSavedNotificationTitle())->send();
    }
}
