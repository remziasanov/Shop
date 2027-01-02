<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\WebhookEndpoints\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Services\Integrations\Webhooks\WebhookFeatures;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWebhookEndpoints extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = WebhookEndpointResource::class;

    public static function helpPageId(): string
    {
        return 'list_webhook_endpoints';
    }

    public function getSubheading(): ?string
    {
        return app(WebhookFeatures::class)->enabled() ? null : __('integrations.webhooks.off_notice');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
