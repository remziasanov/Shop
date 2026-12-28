<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * API-12: which requests the API journal keeps.
 */
enum ApiJournalMode: string
{
    case Writes = 'writes';
    case All = 'all';
}
