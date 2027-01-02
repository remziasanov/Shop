<?php

declare(strict_types=1);

namespace App\Filament\Resources\Automation\AutomationRuns\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Automation\AutomationRuns\AutomationRunResource;
use Filament\Resources\Pages\ListRecords;

class ListAutomationRuns extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = AutomationRunResource::class;

    public static function helpPageId(): string
    {
        return 'list_automation_runs';
    }
}
