<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeSources\Pages;

use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Models\ExchangeSource;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangeSources;
use Filament\Resources\Pages\CreateRecord;

class CreateExchangeSource extends CreateRecord
{
    protected static string $resource = ExchangeSourceResource::class;

    public function getTitle(): string
    {
        return __('integrations.exchange.create_title');
    }

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): ExchangeSource
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return app(ExchangeSources::class)->create($actor, $data);
    }

    protected function getRedirectUrl(): string
    {
        return ExchangeSourceResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
