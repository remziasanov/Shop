<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * State of one YML feed build (FD-09).
 */
enum FeedBuildStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Empty = 'empty';
    case Skipped = 'skipped';
    case Failed = 'failed';

    public function label(): string
    {
        return __('feed.statuses.'.$this->value);
    }
}
