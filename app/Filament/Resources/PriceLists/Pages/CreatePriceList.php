<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceLists\Pages;

use App\Filament\Resources\PriceLists\PriceListResource;
use App\Services\B2b\PriceLists\PriceListService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePriceList extends CreateRecord
{
    protected static string $resource = PriceListResource::class;

    public function getTitle(): string
    {
        return __('b2b.price_lists.create_title');
    }

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PriceListService::class)->create(PriceListResource::actor(), $data);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $messages, string $key): array => ['data.'.$key => $messages])->all());
        }
    }

    protected function getRedirectUrl(): string
    {
        return PriceListResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
