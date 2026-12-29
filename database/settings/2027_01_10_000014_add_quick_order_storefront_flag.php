<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * QO-01, NF-176: a copy of `b2b.quick_order_enabled` in a group every storefront page loads anyway, so that the cart,
 * the cabinet and the header cost no extra query while the quick order is off.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('general.quick_order_storefront', false);
    }

    public function down(): void
    {
        // Sorts after the guarding migration of the stage, so it is rolled back first: the same check, before anything.
        Stage36RollbackGuard::assertAllowed();

        $this->migrator->deleteIfExists('general.quick_order_storefront');
    }
};
