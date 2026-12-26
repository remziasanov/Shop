<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificateBatches\Pages;

use App\Filament\Resources\GiftCertificateBatches\GiftCertificateBatchResource;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListGiftCertificateBatches extends ListRecords
{
    protected static string $resource = GiftCertificateBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('certificates')->label(__('certificates.plural'))->color('gray')->url(GiftCertificateResource::getUrl('index')),
        ];
    }
}
