<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * CR-01, NF-176: a copy of `b2b.credit_enabled` in a group every storefront page loads anyway, so that the cabinet and
 * the checkout cost no extra query while deferred payment is off.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('general.credit_storefront', false);
    }

    public function down(): void
    {
        // Sorts after the guarding migration of the stage, so it is rolled back first: the same check, before anything.
        Stage36RollbackGuard::assertAllowed();

        $this->migrator->deleteIfExists('general.credit_storefront');
    }
};
