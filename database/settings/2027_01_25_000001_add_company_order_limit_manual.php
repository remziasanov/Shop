<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * CO-08: whether the limit of a buyer also refuses orders staff place; off (the default) keeps them unlimited.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('b2b.company_order_limit_manual', false);
    }

    public function down(): void
    {
        Stage36RollbackGuard::assertAllowed();

        $this->migrator->deleteIfExists('b2b.company_order_limit_manual');
    }
};
