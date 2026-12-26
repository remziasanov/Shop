<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\CertificateRefundMode;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Users\AuditLogger;
use App\Settings\LoyaltySettings;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «Сертификаты и бонусы» (NF-148, D-340): three tabs. The certificate switch is locked until certificates
 * can be used in orders (part 1b of stage 34); the points and «Приведи друга» tabs until their parts. The lock is
 * applied on save, not only by disabling the fields.
 */
class ManageLoyaltySettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    protected static string $settings = LoyaltySettings::class;

    protected static string $translationKey = 'loyalty';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static ?int $navigationSort = 74;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('loyalty')->tabs([
                Tab::make(__('certificates.settings.tab'))->schema($this->certificateFields()),
                Tab::make(__('loyalty.settings.points_tab'))->schema([
                    TextEntry::make('points_locked')->hiddenLabel()->state(__('loyalty.settings.points_locked')),
                ]),
                Tab::make(__('loyalty.settings.referral_tab'))->schema([
                    TextEntry::make('referral_locked')->hiddenLabel()->state(__('loyalty.settings.referral_locked')),
                ]),
            ]),
        ])->columns(1);
    }

    /**
     * @return list<Component>
     */
    private function certificateFields(): array
    {
        $locked = ! CertificateFeatures::switchAvailable();

        return [
            TextEntry::make('certificates_state')
                ->hiddenLabel()
                ->state(fn (): string => __($locked ? 'certificates.settings.locked' : (app(CertificateFeatures::class)->enabled() ? 'certificates.settings.on' : 'certificates.settings.off'))),
            Toggle::make('certificates_enabled')
                ->label(__('certificates.settings.enabled'))
                ->disabled($locked),
            TextInput::make('certificate_max_amount')
                ->label(__('certificates.settings.max_amount'))
                ->numeric()->integer()->required()
                ->minValue(CertificateFeatures::MIN_AMOUNT_RUBLES)
                ->maxValue(CertificateFeatures::MAX_AMOUNT_LIMIT_RUBLES),
            TextInput::make('certificate_default_days')
                ->label(__('certificates.settings.default_days'))
                ->helperText(__('certificates.settings.default_days_hint'))
                ->numeric()->integer()->required()->minValue(0)->maxValue(3650),
            TextInput::make('certificate_daily_issue_limit')
                ->label(__('certificates.settings.daily_limit'))
                ->helperText(__('certificates.settings.daily_limit_hint'))
                ->numeric()->integer()->required()->minValue(0)->maxValue(100000000),
            Select::make('certificate_refund_mode')
                ->label(__('certificates.settings.refund_mode'))
                ->options(CertificateRefundMode::options())
                ->required()
                ->selectablePlaceholder(false),
            TextInput::make('certificate_restore_days')
                ->label(__('certificates.settings.restore_days'))
                ->numeric()->integer()->required()->minValue(0)->maxValue(365),
            TextInput::make('certificate_expiry_reminder_days')
                ->label(__('certificates.settings.reminder_days'))
                ->numeric()->integer()->required()->minValue(0)->maxValue(60),
            Toggle::make('certificate_balance_page')
                ->label(__('certificates.settings.balance_page')),
            Textarea::make('certificate_terms')
                ->label(__('certificates.settings.terms'))
                ->rows(4)
                ->maxLength(1000),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (($data['certificate_refund_mode'] ?? null) instanceof CertificateRefundMode) {
            $data['certificate_refund_mode'] = $data['certificate_refund_mode']->value;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        foreach (['certificate_max_amount', 'certificate_default_days', 'certificate_daily_issue_limit', 'certificate_restore_days', 'certificate_expiry_reminder_days'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (int) $data[$key];
            }
        }

        if (array_key_exists('certificate_balance_page', $data)) {
            $data['certificate_balance_page'] = (bool) $data['certificate_balance_page'];
        }

        if (array_key_exists('certificate_refund_mode', $data) && is_string($data['certificate_refund_mode'])) {
            $data['certificate_refund_mode'] = CertificateRefundMode::from($data['certificate_refund_mode']);
        }

        if (array_key_exists('certificate_terms', $data)) {
            $data['certificate_terms'] = trim((string) $data['certificate_terms']);
        }

        // Locked (part 1b): the switch keeps the stored value, whatever the request holds.
        unset($data['certificates_enabled']);

        if (CertificateFeatures::switchAvailable()) {
            $data['certificates_enabled'] = (bool) ($this->data['certificates_enabled'] ?? false);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        app(AuditLogger::class)->record(AuditAction::LoyaltySettingsChanged);
    }
}
