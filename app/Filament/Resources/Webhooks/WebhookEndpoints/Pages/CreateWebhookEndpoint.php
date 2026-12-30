<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\WebhookEndpoints\Pages;

use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use Filament\Resources\Pages\CreateRecord;

class CreateWebhookEndpoint extends CreateRecord
{
    protected static string $resource = WebhookEndpointResource::class;

    public function getTitle(): string
    {
        return __('integrations.webhooks.create_title');
    }

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): WebhookEndpoint
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        [$endpoint, $secret] = app(WebhookEndpoints::class)->create($actor, $data);
        WebhookEndpointResource::flashSecret($endpoint, $secret);

        return $endpoint;
    }

    protected function getRedirectUrl(): string
    {
        return WebhookEndpointResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
