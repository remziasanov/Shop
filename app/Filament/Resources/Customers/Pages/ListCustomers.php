<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\CheckConsentAddressAction;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Users\PermissionService;
use Filament\Resources\Pages\ListRecords;

class ListCustomers extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = CustomerResource::class;

    public static function helpPageId(): string
    {
        return 'list_customers';
    }

    protected function getHeaderActions(): array
    {
        // SB-10, 25.4: the address check for staff who do not open the settings; nothing appears while consent is off.
        return [
            CheckConsentAddressAction::make()->visible(fn (): bool => app(MarketingFeatures::class)->consent()
                && auth()->user() !== null && app(PermissionService::class)->allows(auth()->user(), 'customers.view')),
        ];
    }
}
