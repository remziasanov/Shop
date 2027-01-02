<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\WebhookDeliveries\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Webhooks\WebhookDeliveries\WebhookDeliveryResource;
use Filament\Resources\Pages\ListRecords;

class ListWebhookDeliveries extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = WebhookDeliveryResource::class;

    public static function helpPageId(): string
    {
        return 'list_webhook_deliveries';
    }
}
