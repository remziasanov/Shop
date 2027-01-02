<?php

declare(strict_types=1);

namespace App\Filament\Resources\Referrals\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Referrals\ReferralResource;
use Filament\Resources\Pages\ListRecords;

class ListReferrals extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ReferralResource::class;

    public static function helpPageId(): string
    {
        return 'list_referrals';
    }
}
