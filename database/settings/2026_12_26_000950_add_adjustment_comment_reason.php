<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * SJ-11: the reason that needs a comment is chosen in the settings, not recognised by its text.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('warehouse.adjustment_comment_reason', 'Другое');
    }

    public function down(): void
    {
        $this->migrator->delete('warehouse.adjustment_comment_reason');
    }
};
