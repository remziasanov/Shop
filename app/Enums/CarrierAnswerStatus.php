<?php

declare(strict_types=1);

namespace App\Enums;

/** What one service answered for one calculation (DL-09). */
enum CarrierAnswerStatus: string
{
    case Fresh = 'fresh';
    /** A copy kept for a week, used because the service failed (source `carrier_cached`). */
    case Stale = 'stale';
    case Refusal = 'refusal';
    case Failed = 'failed';
    /** Not asked at all: a submit with nothing stored, or too many calculations of one visitor. No price is known. */
    case NotAsked = 'not_asked';
    case TooHeavy = 'too_heavy';
    /** The city is unknown to the service and no index was given. */
    case NoPlace = 'no_place';
}
