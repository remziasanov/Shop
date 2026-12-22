<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What queued a YML feed build (FD-09, FD-10).
 */
enum FeedBuildTrigger: string
{
    case Schedule = 'schedule';
    case Import = 'import';
    case Settings = 'settings';
    case Manual = 'manual';

    public function label(): string
    {
        return __('feed.triggers.'.$this->value);
    }
}
