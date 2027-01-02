<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Подсказки» (stage 37, TZ 47, HN-01). Unlike other functions the hints are on after the update: the
 * owner's decision D-429 (an exception from D-234; only the look of the admin panel changes).
 */
class HelpSettings extends Settings
{
    // HN-01, HN-06, HN-07: «Как это работает» blocks and function status lines on the settings pages.
    public bool $hints_enabled;

    // HN-01, HN-02: the «Запуск магазина» checklist on the dashboard.
    public bool $checklist_enabled;

    // HN-10: «Справка», «Подробнее» links and help results of the header search.
    public bool $center_enabled;

    /**
     * HN-03: keys of the checklist steps ticked by hand («Проверил»).
     *
     * @var list<string>
     */
    public array $checklist_checked;

    // HN-03: «Скрыть чек-лист»; «Показать снова» on the «Подсказки» page.
    public bool $checklist_hidden;

    public static function group(): string
    {
        return 'help';
    }
}
