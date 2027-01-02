<?php

declare(strict_types=1);

namespace App\Services\Help;

/** The two CronTab lines of AD-11, the only source for the cron page and the «cron» help article (HN-15). */
final class HelpCronLines
{
    /** Typical PHP binary on Beget; the actual version depends on the site settings. */
    public const SUGGESTED_PHP = '/usr/local/php/cgi/8.3/bin/php';

    public static function scheduler(): string
    {
        return self::line('artisan schedule:run');
    }

    public static function queue(): string
    {
        return self::line('artisan queue:work --stop-when-empty --max-time=50 --tries=3');
    }

    private static function line(string $command): string
    {
        return '* * * * * cd '.base_path().' && '.self::SUGGESTED_PHP.' '.$command.' >> /dev/null 2>&1';
    }
}
