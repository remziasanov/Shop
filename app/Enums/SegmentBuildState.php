<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * State of a segment build (SG-02).
 */
enum SegmentBuildState: string
{
    case Idle = 'idle';
    case Building = 'building';
    case Failed = 'failed';
}
