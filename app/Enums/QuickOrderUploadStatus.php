<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * QO-03: the state of a large quick order file.
 */
enum QuickOrderUploadStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Done = 'done';
    case Failed = 'failed';
}
