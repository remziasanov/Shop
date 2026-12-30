<?php

declare(strict_types=1);

namespace App\Filament\Resources\Automation\AutomationRules\Pages;

use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Models\AutomationRule;
use App\Services\Automation\AutomationRules;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateAutomationRule extends CreateRecord
{
    protected static string $resource = AutomationRuleResource::class;

    public function getTitle(): string
    {
        return __('automation.rules.create_title');
    }

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): AutomationRule
    {
        try {
            return app(AutomationRules::class)->create(AutomationRuleResource::actor(), $data);
        } catch (ValidationException $e) {
            // Some refusals belong to no single field.
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            throw $e;
        }
    }

    protected function getRedirectUrl(): string
    {
        return AutomationRuleResource::getUrl('index');
    }
}
