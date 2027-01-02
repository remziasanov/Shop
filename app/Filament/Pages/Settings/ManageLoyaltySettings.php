<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\CertificateRefundMode;
use App\Enums\ReferralSuspicious;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\ReferralFeatures;
use App\Services\Users\AuditLogger;
use App\Settings\LoyaltySettings;
use BackedEnum;
use Closure;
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
 * Settings → «Сертификаты и бонусы» (NF-148, D-340): three tabs; each says whether its feature works and what it lacks.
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
            Tabs::make('loyalty')->persistTabInQueryString()->tabs([
                Tab::make(__('certificates.settings.tab'))->schema($this->certificateFields()),
                Tab::make(__('loyalty.settings.points_tab'))->schema($this->pointFields()),
                Tab::make(__('loyalty.settings.referral_tab'))->schema($this->referralFields()),
            ]),
        ])->columns(1);
    }

    /**
     * LP-01…LP-29 (NF-148).
     *
     * @return list<Component>
     */
    private function pointFields(): array
    {
        $number = fn (string $name, int $min, int $max): TextInput => TextInput::make($name)
            ->label(__('loyalty.settings.fields.'.$name))
            ->numeric()->integer()->required()->minValue($min)->maxValue($max);
        $toggle = fn (string $name): Toggle => Toggle::make($name)->label(__('loyalty.settings.fields.'.$name));

        return [
            TextEntry::make('points_state')
                ->hiddenLabel()
                ->state(fn (): string => __(app(LoyaltyFeatures::class)->enabled() ? 'loyalty.settings.on' : 'loyalty.settings.off')),
            $toggle('points_enabled')->helperText(__('loyalty.settings.hints.points_enabled')),
            TextInput::make('points_accrual_percent')
                ->label(__('loyalty.settings.fields.points_accrual_percent'))
                ->required()->inputMode('decimal')->rule('numeric')->rule('min:0.1')->rule('max:50')->rule('decimal:0,2'),
            $number('points_min_order', 0, 10000000),
            $toggle('points_accrue_on_certificate'),
            $number('points_hold_days', 0, 60),
            $number('points_expiry_days', 0, 1095)->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if ((int) $value !== 0 && (int) $value < 30) {
                    $fail(__('loyalty.settings.expiry_invalid'));
                }
            }),
            $number('points_spend_limit_percent', 1, 99),
            $number('points_spend_min_order', 0, 10000000),
            $toggle('points_with_promo'),
            $toggle('points_restore_on_return'),
            $number('points_restore_days', 0, 90),
            $toggle('points_expiry_reminder'),
            $number('points_expiry_reminder_days', 3, 60),
            $number('points_reminder_min', 1, 100000),
            $toggle('points_show_hints'),
            $number('points_manual_max', 1, 1000000),
            Textarea::make('points_terms')
                ->label(__('loyalty.settings.fields.points_terms'))
                ->rows(4)
                ->maxLength(2000),
        ];
    }

    /**
     * LP-36…LP-43 (NF-148).
     *
     * @return list<Component>
     */
    private function referralFields(): array
    {
        $number = fn (string $name, int $min, int $max): TextInput => TextInput::make($name)
            ->label(__('loyalty.settings.fields.'.$name))
            ->numeric()->integer()->required()->minValue($min)->maxValue($max);

        return [
            TextEntry::make('referral_state')
                ->hiddenLabel()
                ->state(fn (): string => $this->referralState()),
            Toggle::make('referral_enabled')->label(__('loyalty.settings.fields.referral_enabled'))->helperText(__('loyalty.settings.hints.referral_enabled')),
            $number('referral_referrer_points', 0, 10000),
            $number('referral_friend_points', 0, 10000),
            $number('referral_min_order', 0, 10000000),
            $number('referral_cookie_days', 1, 90),
            $number('referral_order_days', 1, 365),
            $number('referral_monthly_limit', 0, 1000),
            $number('referral_total_limit', 0, 100000),
            Select::make('referral_suspicious')
                ->label(__('loyalty.settings.fields.referral_suspicious'))
                ->helperText(__('loyalty.settings.hints.referral_suspicious'))
                ->options(ReferralSuspicious::options())
                ->required()
                ->selectablePlaceholder(false),
            Toggle::make('referral_restore_on_return_cancel')
                ->label(__('loyalty.settings.fields.referral_restore_on_return_cancel')),
            Textarea::make('referral_terms')
                ->label(__('loyalty.settings.fields.referral_terms'))
                ->rows(4)
                ->maxLength(2000),
        ];
    }

    private function referralState(): string
    {
        $features = app(ReferralFeatures::class);
        $settings = app(LoyaltySettings::class);
        $missing = array_map(fn (string $key): string => __('loyalty.settings.referral_needs.'.$key), $features->missing());
        $state = match (true) {
            ! $settings->referral_enabled => __('loyalty.settings.referral_off'),
            $missing !== [] => __('loyalty.settings.referral_inactive'),
            default => __('loyalty.settings.referral_on'),
        };

        if ($missing !== []) {
            $state .= ' '.__('loyalty.settings.referral_missing', ['list' => implode('; ', $missing)]);
        }

        // LP-42: without a waiting time a return cannot take the bonus back.
        return $settings->points_hold_days === 0 ? $state.' '.__('loyalty.settings.referral_no_hold') : $state;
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
                ->helperText(__('certificates.settings.hints.certificates_enabled'))
                ->disabled($locked),
            TextInput::make('certificate_max_amount')
                ->label(__('certificates.settings.max_amount'))
                ->numeric()->integer()->required()
                ->minValue(CertificateFeatures::MIN_AMOUNT_RUBLES)
                ->maxValue(CertificateFeatures::MAX_AMOUNT_LIMIT_RUBLES),
            TextInput::make('certificate_default_days')
                ->label(__('certificates.settings.default_days'))
                ->helperText(__('certificates.settings.hints.certificate_default_days'))
                ->numeric()->integer()->required()->minValue(0)->maxValue(3650),
            TextInput::make('certificate_daily_issue_limit')
                ->label(__('certificates.settings.daily_limit'))
                ->helperText(__('certificates.settings.hints.certificate_daily_issue_limit'))
                ->numeric()->integer()->required()->minValue(0)->maxValue(100000000),
            Select::make('certificate_refund_mode')
                ->label(__('certificates.settings.refund_mode'))
                ->helperText(__('certificates.settings.hints.certificate_refund_mode'))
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

        if (($data['referral_suspicious'] ?? null) instanceof ReferralSuspicious) {
            $data['referral_suspicious'] = $data['referral_suspicious']->value;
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

        foreach (['points_min_order', 'points_hold_days', 'points_expiry_days', 'points_spend_limit_percent', 'points_spend_min_order',
            'points_restore_days', 'points_expiry_reminder_days', 'points_reminder_min', 'points_manual_max'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (int) $data[$key];
            }
        }

        foreach (['points_enabled', 'points_accrue_on_certificate', 'points_with_promo', 'points_restore_on_return', 'points_expiry_reminder', 'points_show_hints'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (bool) $data[$key];
            }
        }

        if (array_key_exists('points_accrual_percent', $data)) {
            $data['points_accrual_percent'] = bcadd(str_replace(',', '.', (string) $data['points_accrual_percent']), '0', 2);
        }

        if (array_key_exists('points_terms', $data)) {
            $data['points_terms'] = trim((string) $data['points_terms']);
        }

        foreach (['referral_referrer_points', 'referral_friend_points', 'referral_min_order', 'referral_cookie_days', 'referral_order_days',
            'referral_monthly_limit', 'referral_total_limit'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (int) $data[$key];
            }
        }

        foreach (['referral_enabled', 'referral_restore_on_return_cancel'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (bool) $data[$key];
            }
        }

        if (array_key_exists('referral_suspicious', $data) && is_string($data['referral_suspicious'])) {
            $data['referral_suspicious'] = ReferralSuspicious::from($data['referral_suspicious']);
        }

        if (array_key_exists('referral_terms', $data)) {
            $data['referral_terms'] = trim((string) $data['referral_terms']);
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
