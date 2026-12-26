<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * LP-26: the day of the last points reminder run («once a day»), kept in the settings so that a cleared cache does not
 * repeat it.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('loyalty.points_reminded_on', null);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('loyalty.points_reminded_on');
    }
};
