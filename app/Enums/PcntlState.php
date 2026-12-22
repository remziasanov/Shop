<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the PHP CLI offers for the queue worker's job timeouts (D-214). `Disabled` is the dangerous one: Laravel's
 * worker only checks `extension_loaded('pcntl')`, so it calls functions that `disable_functions` removed and dies.
 */
enum PcntlState: string
{
    case Usable = 'usable';
    case Missing = 'missing';
    case Disabled = 'disabled';
}
