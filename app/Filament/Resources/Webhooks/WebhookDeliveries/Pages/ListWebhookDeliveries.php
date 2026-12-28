<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\WebhookDeliveries\Pages;

use App\Filament\Resources\Webhooks\WebhookDeliveries\WebhookDeliveryResource;
use Filament\Resources\Pages\ListRecords;

class ListWebhookDeliveries extends ListRecords
{
    protected static string $resource = WebhookDeliveryResource::class;
}
