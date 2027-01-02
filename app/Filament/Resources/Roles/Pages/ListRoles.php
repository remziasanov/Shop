<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Roles\RoleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRoles extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = RoleResource::class;

    public static function helpPageId(): string
    {
        return 'list_roles';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
