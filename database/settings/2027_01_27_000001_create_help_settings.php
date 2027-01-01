<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Stage 37 (TZ 47, HN-01): the admin hints. On after the update by the owner's decision D-429.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('help.hints_enabled', true);
        $this->migrator->add('help.checklist_enabled', true);
        $this->migrator->add('help.checklist_checked', []);
        $this->migrator->add('help.checklist_hidden', false);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('help.hints_enabled');
        $this->migrator->deleteIfExists('help.checklist_enabled');
        $this->migrator->deleteIfExists('help.checklist_checked');
        $this->migrator->deleteIfExists('help.checklist_hidden');
    }
};
