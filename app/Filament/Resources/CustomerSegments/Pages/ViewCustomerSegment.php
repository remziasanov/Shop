<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Pages;

use App\Filament\Resources\CustomerSegments\CustomerSegmentResource;
use App\Filament\Resources\CustomerSegments\Support\SegmentActions;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewCustomerSegment extends ViewRecord
{
    protected static string $resource = CustomerSegmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            SegmentActions::rebuild(),
            SegmentActions::export(),
            SegmentActions::delete(),
        ];
    }
}
