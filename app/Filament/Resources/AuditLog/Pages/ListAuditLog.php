<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditLog\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\AuditLog\AuditLogResource;
use Filament\Resources\Pages\ListRecords;

class ListAuditLog extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = AuditLogResource::class;

    public static function helpPageId(): string
    {
        return 'list_audit_log';
    }
}
