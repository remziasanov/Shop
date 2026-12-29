<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * QO-05: the tab of a line of the quick order preview.
 */
enum QuickOrderLineStatus: string
{
    case Ready = 'ready';
    case Attention = 'attention';
    case NotFound = 'not_found';
}
