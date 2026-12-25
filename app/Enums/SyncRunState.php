<?php

declare(strict_types=1);

namespace App\Enums;

/** PP-05: state of a pickup point synchronisation run. */
enum SyncRunState: string
{
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
}
