<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What happened when a build of a segment was asked for (SG-06).
 */
enum SegmentBuildStart: string
{
    case Started = 'started';
    /** The figures of the customers were never calculated: they are calculated first, the build follows. */
    case WaitingForStats = 'waiting_stats';
    case Disabled = 'disabled';
    /** A condition refers to a deleted category, group or product, or is not valid any more. */
    case Broken = 'broken';
}
