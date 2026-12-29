<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AR-02: one of the six Filament tones (never a free colour).
 */
enum TagTone: string
{
    case Primary = 'primary';
    case Success = 'success';
    case Warning = 'warning';
    case Danger = 'danger';
    case Info = 'info';
    case Gray = 'gray';
}
