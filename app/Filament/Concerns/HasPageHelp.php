<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Support\PageHelp;

/**
 * HN-07: the «Как это работает» block at the top of a page. Using the trait and adding `help_pages.<page id>.intro`
 * (a list of up to four short lines) is all a page needs; {@see PageHelp} renders the block. Part of
 * {@see AdminOnlySettingsPage}; the list pages of resources override {@see helpPageId()} with their list id (HN-12).
 */
trait HasPageHelp
{
    public static function helpPageId(): string
    {
        return static::$translationKey;
    }
}
