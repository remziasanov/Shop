<?php

declare(strict_types=1);

namespace App\Filament\Resources\Automation\AutomationRules\Pages;

use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Models\AutomationRule;
use App\Services\Automation\AutomationRules;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditAutomationRule extends EditRecord
{
    protected static string $resource = AutomationRuleResource::class;

    public function getTitle(): string
    {
        return __('automation.rules.edit_title');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return AutomationRuleResource::toForm($data);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof AutomationRule, 404);

        try {
            return app(AutomationRules::class)->update(AutomationRuleResource::actor(), $record, $data + ['conditions' => []]);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            throw $e;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            AutomationRuleResource::checkAction(),
            DeleteAction::make()
                ->modalHeading(__('automation.rules.delete_title'))
                ->modalDescription(__('automation.rules.delete_confirm'))
                ->using(function (AutomationRule $record): bool {
                    app(AutomationRules::class)->delete(AutomationRuleResource::actor(), $record);

                    return true;
                }),
        ];
    }
}
