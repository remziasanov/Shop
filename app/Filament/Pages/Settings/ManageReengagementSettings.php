<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\TriggerChain;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Reengagement\AbandonedCartTab;
use App\Filament\Pages\Settings\Sections\Reengagement\ChainsTab;
use App\Filament\Pages\Settings\Sections\Reengagement\ConsentTab;
use App\Filament\Pages\Settings\Sections\Reengagement\MailingsTab;
use App\Filament\Pages\Settings\Sections\Reengagement\SegmentsTab;
use App\Filament\Pages\Settings\Sections\Reengagement\SendingTab;
use App\Filament\Pages\Settings\Sections\Reengagement\TemplatesTab;
use App\Filament\Support\CheckConsentAddressAction;
use App\Jobs\RecalculateCustomerStats;
use App\Models\User;
use App\Services\Marketing\ChainOptions;
use App\Services\Marketing\ChainState;
use App\Services\Marketing\ConsentSummary;
use App\Services\Marketing\ConsentTexts;
use App\Services\Marketing\MarketingCancellation;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\MarketingMailer;
use App\Services\Marketing\MarketingPause;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Users\AuditLogger;
use App\Settings\ReengagementSettings;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Settings → «Рассылки» (NF-115). Every tab is a class of its own in Sections/Reengagement; a tab stays hidden until
 * its feature exists (`isLive()`; hidden fields are not saved).
 */
class ManageReengagementSettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    /** The tabs in display order. */
    public const TABS = [ConsentTab::class, SendingTab::class, SegmentsTab::class, AbandonedCartTab::class, ChainsTab::class, MailingsTab::class, TemplatesTab::class];

    private const INTEGERS = [
        'email_per_hour', 'email_per_day', 'telegram_per_minute', 'customer_interval_days', 'attribution_days', 'log_retention_months', 'consent_log_keep_months',
        'abandoned_cart_delay_hours', 'abandoned_cart_interval_days', 'abandoned_cart_promo_days', 'abandoned_cart_promo_interval_days',
        'welcome_delay_hours', 'winback_days', 'winback_max_days', 'repeat_days', 'chains_per_day', 'mailing_min_interval_days',
    ];

    private const FLAGS = [
        'consent_enabled', 'adult_in_messages', 'segments_enabled', 'abandoned_cart_enabled', 'abandoned_cart_email', 'abandoned_cart_telegram',
        'abandoned_cart_single_channel', 'abandoned_cart_promo_enabled', 'abandoned_cart_promo_stackable', 'chains_enabled',
        'chain_welcome_enabled', 'chain_winback_enabled', 'chain_repeat_enabled', 'mailings_enabled', 'mail_templates_enabled',
    ];

    /** Decimal strings (rubles or percent). */
    private const DECIMALS = ['abandoned_cart_min_total', 'abandoned_cart_promo_value', 'abandoned_cart_promo_min_total'];

    protected static string $settings = ReengagementSettings::class;

    protected static string $translationKey = 'reengagement';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 68;

    /** @var list<string> names of the fields the last save changed (RB-12) */
    private array $changedFields = [];

    public static function getNavigationLabel(): string
    {
        return __('reengagement.settings.title');
    }

    public function getTitle(): string
    {
        return __('reengagement.settings.title');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('reengagement')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    protected function getHeaderActions(): array
    {
        return [CheckConsentAddressAction::make(), $this->testMailboxAction(), $this->resumeAction()];
    }

    private function testMailboxAction(): Action
    {
        return Action::make('testMailbox')
            ->label(__('reengagement.mailbox.test'))
            ->color('gray')
            ->visible(fn (): bool => $this->canEdit())
            ->action(function (): void {
                $this->guarded(function (User $actor): void {
                    try {
                        app(MarketingMailer::class)->sendTest($actor);
                    } catch (AuthorizationException $e) {
                        throw $e;
                    } catch (Throwable $e) {
                        report(MailDeliveryException::sanitize($e, anyAddress: true));
                        Notification::make()->danger()->title(__('reengagement.mailbox.test_failed'))->send();

                        return;
                    }

                    Notification::make()->success()->title(__('reengagement.mailbox.test_sent'))->send();
                });
            });
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label(__('reengagement.pause.resume'))
            ->color('warning')
            ->visible(fn (): bool => $this->canEdit() && app(MarketingPause::class)->emailPausedUntil() !== null)
            ->action(fn () => $this->guarded(function (User $actor): void {
                app(MarketingPause::class)->resume($actor);
                Notification::make()->success()->title(__('reengagement.pause.resumed'))->send();
            }));
    }

    /**
     * @param  callable(User): void  $callback
     */
    private function guarded(callable $callback): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            $callback($actor);
        } catch (AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage() !== '' ? $e->getMessage() : __('reengagement.forbidden'))->send();
        }
    }

    /**
     * Converts the form values to the property types. Only the fields of visible tabs are in the data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        foreach (self::INTEGERS as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = (int) $data[$field];
            }
        }

        foreach (self::DECIMALS as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::decimal($data[$field]);
            }
        }

        if (array_key_exists('allowed_link_hosts', $data)) {
            $data['allowed_link_hosts'] = array_values(array_unique(array_map(fn (mixed $host): string => mb_strtolower(trim((string) $host)), (array) $data['allowed_link_hosts'])));
        }

        if (array_key_exists('repeat_category_ids', $data)) {
            $data['repeat_category_ids'] = array_values(array_map('intval', (array) $data['repeat_category_ids']));
        }

        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = (bool) $data[$flag];
            }
        }

        foreach (['consent_label', 'ad_label', 'reply_to'] as $text) {
            if (array_key_exists($text, $data)) {
                $data[$text] = trim((string) $data[$text]);
            }
        }

        if (array_key_exists('consent_page_id', $data)) {
            $data['consent_page_id'] = filled($data['consent_page_id']) ? (int) $data['consent_page_id'] : null;
        }

        if (array_key_exists('send_weekdays', $data)) {
            $days = array_map('intval', (array) $data['send_weekdays']);
            sort($days);
            $data['send_weekdays'] = $days;
        }

        if (array_key_exists('legal_checks', $data)) {
            $data['legal_checks'] = array_values(array_intersect(ConsentTab::LEGAL_STEPS, (array) $data['legal_checks']));
        }

        // The services write their own fields meanwhile (NF-115): read the settings again right before the save.
        $settings = app(ReengagementSettings::class);
        $settings->refresh();

        if (array_key_exists('chain_options', $data)) {
            $data['chain_options'] = $this->chainOptions((array) $data['chain_options'], $settings->chain_options);
        }

        $this->changedFields = array_values(array_filter(array_keys($data), fn (string $field): bool => $settings->{$field} !== $data[$field]));

        return $data;
    }

    /**
     * Fields a chain form does not show (they are hidden) keep their stored values.
     *
     * @param  array<array-key, mixed>  $submitted
     * @param  array<array-key, mixed>  $stored
     * @return array<string, array<string, mixed>>
     */
    private function chainOptions(array $submitted, array $stored): array
    {
        $result = [];

        foreach (TriggerChain::cases() as $chain) {
            $options = array_merge(ChainOptions::DEFAULTS, (array) ($stored[$chain->value] ?? []), (array) ($submitted[$chain->value] ?? []));

            foreach (['email', 'telegram', 'promo_stackable'] as $flag) {
                $options[$flag] = (bool) $options[$flag];
            }

            foreach (['segment_id', 'promo_code_id'] as $id) {
                $options[$id] = filled($options[$id]) ? (int) $options[$id] : null;
            }

            $options['promo_days'] = (int) $options['promo_days'];

            foreach (['promo_value', 'promo_min_total'] as $amount) {
                $options[$amount] = self::decimal($options[$amount]);
            }

            $result[$chain->value] = $options;
        }

        return $result;
    }

    private static function decimal(mixed $value): string
    {
        return Money::toRubles(Money::fromRubles(filled($value) ? (string) $value : '0'));
    }

    /**
     * The chain options that were never saved show their defaults.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        foreach (TriggerChain::cases() as $chain) {
            $data['chain_options'][$chain->value] = array_merge(ChainOptions::DEFAULTS, $data['chain_options'][$chain->value] ?? []);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->changedFields !== []) {
            app(AuditLogger::class)->record(AuditAction::ReengagementSettingsChanged, data: ['fields' => $this->changedFields]);
        }

        // TC-01: remember when each chain started; TC-06: switching off cancels what is queued.
        app(ChainState::class)->sync();
        app(MarketingCancellation::class)->cancelSwitchedOff();

        // SG-06, TC-01: figures kept before a pause are brought up to date at once (all of them the first time) when
        // segments or chains are switched on.
        if (array_intersect(['consent_enabled', 'segments_enabled', 'chains_enabled'], $this->changedFields) !== []
            && app(MarketingFeatures::class)->statsNeeded()) {
            RecalculateCustomerStats::dispatch();
        }

        // SB-08: a changed label, page or page text makes a new version.
        app(ConsentTexts::class)->sync();
        Cache::forget(ConsentSummary::CACHE_KEY);
    }
}
