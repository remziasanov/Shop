<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-151, LP-42: the mark «there is at least one invitation», written by the referral services only; and the choice
 * whether cancelling a return gives a cancelled bonus back (off).
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('loyalty.referral_used_at', null);
        $this->migrator->add('loyalty.referral_restore_on_return_cancel', false);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('loyalty.referral_used_at');
        $this->migrator->deleteIfExists('loyalty.referral_restore_on_return_cancel');
    }
};
