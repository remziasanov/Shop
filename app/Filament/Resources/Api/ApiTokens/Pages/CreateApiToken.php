<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiTokens\Pages;

use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Models\ApiToken;
use App\Services\Integrations\Api\ApiTokens;
use Filament\Resources\Pages\CreateRecord;

class CreateApiToken extends CreateRecord
{
    protected static string $resource = ApiTokenResource::class;

    public function getTitle(): string
    {
        return __('integrations.api.create_title');
    }

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): ApiToken
    {
        [$token, $value] = ApiTokenResource::guarded(fn (): array => app(ApiTokens::class)->create(ApiTokenResource::actor(), $data));
        ApiTokenResource::flashToken($token, $value);

        return $token;
    }

    protected function getRedirectUrl(): string
    {
        return ApiTokenResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
