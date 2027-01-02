<?php

declare(strict_types=1);

namespace App\Filament\Resources\Automation\AutomationRules\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Models\AutomationRule;
use App\Services\Automation\AutomationFeatures;
use App\Services\Automation\AutomationRules;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListAutomationRules extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = AutomationRuleResource::class;

    public static function helpPageId(): string
    {
        return 'list_automation_rules';
    }

    public function getSubheading(): ?string
    {
        return app(AutomationFeatures::class)->enabled() ? null : __('automation.rules.off_notice');
    }

    protected function getHeaderActions(): array
    {
        return [
            // AR-09.
            Action::make('presets')
                ->label(__('automation.rules.presets'))
                ->color('gray')
                ->authorize(fn (): bool => Gate::allows('create', AutomationRule::class))
                ->schema([
                    CheckboxList::make('presets')
                        ->label(__('automation.rules.presets_field'))
                        ->helperText(__('automation.rules.presets_hint'))
                        ->options(fn (): array => collect(app(AutomationRules::class)->availablePresets())->mapWithKeys(fn (string $preset): array => [$preset => __('automation.presets.'.$preset)])->all())
                        ->required(),
                ])
                ->action(function (array $data): void {
                    AutomationRuleResource::guarded(function () use ($data): void {
                        $count = app(AutomationRules::class)->createFromPresets(AutomationRuleResource::actor(), (array) $data['presets']);
                        Notification::make()->success()->title(__('automation.rules.presets_done', ['count' => $count]))->send();
                    });
                }),
            CreateAction::make(),
        ];
    }
}
