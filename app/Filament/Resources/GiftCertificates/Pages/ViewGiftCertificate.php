<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificates\Pages;

use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\GiftCertificates\Support\CertificateActions;
use Filament\Resources\Pages\ViewRecord;

class ViewGiftCertificate extends ViewRecord
{
    protected static string $resource = GiftCertificateResource::class;

    protected function getHeaderActions(): array
    {
        return CertificateActions::card();
    }
}
