<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * SF-47: the term of the «Спасибо» link; 0 (the default) keeps it open for good, as before.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('sales.thanks_link_days', 0);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('sales.thanks_link_days');
    }
};
