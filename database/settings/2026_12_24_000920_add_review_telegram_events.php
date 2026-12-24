<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * RV-25, RV-26: the customer events of reviews. On by default, but they act only while reviews (and, for the reminder,
 * the reminders) are enabled.
 */
return new class extends SettingsMigration
{
    private const EVENTS = ['notify_review_status', 'notify_review_reply', 'notify_review_request'];

    public function up(): void
    {
        foreach (self::EVENTS as $name) {
            $this->migrator->add('telegram.'.$name, true);
        }
    }

    public function down(): void
    {
        foreach (self::EVENTS as $name) {
            $this->migrator->delete('telegram.'.$name);
        }
    }
};
