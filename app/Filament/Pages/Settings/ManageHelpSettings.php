<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Services\Help\ChecklistWriter;
use App\Services\Help\SetupChecklist;
use App\Services\Help\SetupStep;
use App\Services\Users\AuditLogger;
use App\Settings\HelpSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «Подсказки» (HN-01, HN-03): what the admin panel shows to help the staff.
 */
class ManageHelpSettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    protected static string $settings = HelpSettings::class;

    protected static string $translationKey = 'help';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static ?int $navigationSort = 91;

    public static function getNavigationLabel(): string
    {
        return __('help.settings.title');
    }

    public function getTitle(): string
    {
        return __('help.settings.title');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('help.settings.section'))->schema([
                Toggle::make('hints_enabled')
                    ->label(__('help.settings.hints_enabled'))
                    ->helperText(__('help.settings.hints_enabled_hint')),
                Toggle::make('checklist_enabled')
                    ->label(__('help.settings.checklist_enabled'))
                    ->helperText(__('help.settings.checklist_enabled_hint')),
                Toggle::make('center_enabled')
                    ->label(__('help.settings.center_enabled'))
                    ->helperText(__('help.settings.center_enabled_hint')),
            ]),
            Section::make(__('help.settings.checklist'))->schema([
                Text::make(__('help.settings.hidden'))->visible(fn (): bool => app(HelpSettings::class)->checklist_hidden),
                Text::make(fn (): string => $this->checkedText()),
                Actions::make([
                    Action::make('showChecklist')
                        ->label(__('help.settings.show_again'))
                        ->visible(fn (): bool => app(HelpSettings::class)->checklist_hidden && $this->canEdit())
                        ->authorize(fn (): bool => $this->canEdit())
                        ->action(fn () => $this->write(fn (ChecklistWriter $writer) => $writer->show())),
                    Action::make('uncheckAll')
                        ->label(__('help.settings.uncheck_all'))
                        ->color('gray')
                        ->visible(fn (): bool => app(HelpSettings::class)->checklist_checked !== [] && $this->canEdit())
                        ->authorize(fn (): bool => $this->canEdit())
                        ->action(fn () => $this->write(fn (ChecklistWriter $writer) => $writer->uncheckAll())),
                ])->key('checklistActions'),
            ]),
        ])->columns(1);
    }

    /**
     * RB-12: a change of this page goes to the journal, without the values.
     */
    protected function afterSave(): void
    {
        app(AuditLogger::class)->record(AuditAction::HelpSettingsChanged);
    }

    /**
     * @param  \Closure(ChecklistWriter): void  $change
     */
    private function write(\Closure $change): void
    {
        abort_unless($this->canEdit(), 403);

        $change(app(ChecklistWriter::class));

        Notification::make()->success()->title((string) $this->getSavedNotificationTitle())->send();
    }

    private function checkedText(): string
    {
        $checked = app(HelpSettings::class)->checklist_checked;
        $titles = array_map(
            fn (SetupStep $step): string => $step->title(),
            array_filter(app(SetupChecklist::class)->steps(), fn (SetupStep $step): bool => in_array($step->key, $checked, true)),
        );

        return $titles === []
            ? __('help.settings.nothing_checked')
            : __('help.settings.checked', ['steps' => implode('; ', $titles)]);
    }
}
