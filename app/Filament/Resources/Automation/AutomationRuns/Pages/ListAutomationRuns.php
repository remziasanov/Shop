<?php

declare(strict_types=1);

namespace App\Filament\Resources\Automation\AutomationRuns\Pages;

use App\Filament\Resources\Automation\AutomationRuns\AutomationRunResource;
use Filament\Resources\Pages\ListRecords;

class ListAutomationRuns extends ListRecords
{
    protected static string $resource = AutomationRunResource::class;
}
