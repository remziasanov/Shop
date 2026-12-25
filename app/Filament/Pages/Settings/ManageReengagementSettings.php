<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Reengagement\AbandonedCartTab;
use App\Filament\Pages\Settings\Sections\Reengagement\ChainsTab;
use App\Filament\Pages\Settings\Sections\Reengagement\ConsentTab;
use App\Filament\Pages\Settings\Sections\Reengagement\MailingsTab;
use App\Filament\Pages\Settings\Sections\Reengagement\SegmentsTab;
use App\Filament\Pages\Settings\Sections\Reengagement\SendingTab;
use App\Filament\Pages\Settings\Sections\Reengagement\TemplatesTab;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Services\Marketing\ConsentAdmin;
use App\Services\Marketing\ConsentSummary;
use App\Services\Marketing\ConsentTexts;
use App\Services\Marketing\MarketingMailer;
use App\Services\Marketing\MarketingPause;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\ReengagementSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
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

    private const INTEGERS = ['email_per_hour', 'email_per_day', 'telegram_per_minute', 'customer_interval_days', 'attribution_days', 'log_retention_months', 'consent_log_keep_months'];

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
            Tabs::make('reengagement')->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    protected function getHeaderActions(): array
    {
        return [$this->checkAddressAction(), $this->testMailboxAction(), $this->resumeAction()];
    }

    /**
     * SB-10: the journal rows of the address of a complaint.
     */
    private function checkAddressAction(): Action
    {
        return Action::make('checkAddress')
            ->label(__('consent.admin.check_address'))
            ->color('gray')
            ->visible(fn (): bool => $this->may('customers.view'))
            ->schema([
                TextInput::make('email')->label(__('consent.admin.email'))->email()->required()->maxLength(190),
            ])
            ->action(function (array $data): void {
                $this->guarded(function (User $actor) use ($data): void {
                    $rows = app(ConsentAdmin::class)->lookup($actor, (string) $data['email']);
                    $lines = $rows->map(fn (MarketingConsent $row): string => e(implode(' · ', array_filter([
                        $row->created_at?->format('d.m.Y H:i'),
                        $row->channel->label(),
                        $row->action->label(),
                        $row->source->label(),
                        $row->consentText?->label,
                    ]))))->implode('<br>');

                    Notification::make()->persistent()
                        ->title(__($rows->isEmpty() ? 'consent.admin.nothing_found' : 'consent.admin.found'))
                        ->body($lines)
                        ->send();
                });
            });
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
                        report($e);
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

    private function may(string $permission): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(PermissionService::class)->allows($user, $permission);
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

        foreach (['consent_enabled', 'adult_in_messages', 'segments_enabled', 'abandoned_cart_enabled', 'chains_enabled', 'mailings_enabled', 'mail_templates_enabled'] as $flag) {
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
        $this->changedFields = array_values(array_filter(array_keys($data), fn (string $field): bool => $settings->{$field} !== $data[$field]));

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->changedFields !== []) {
            app(AuditLogger::class)->record(AuditAction::ReengagementSettingsChanged, data: ['fields' => $this->changedFields]);
        }

        // SB-08: a changed label, page or page text makes a new version.
        app(ConsentTexts::class)->sync();
        Cache::forget(ConsentSummary::CACHE_KEY);
    }
}
