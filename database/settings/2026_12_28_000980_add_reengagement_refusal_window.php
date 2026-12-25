<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * ML-07: the outcomes of the last mail attempts (the breaker by share) and the deliveries seen since the last refusal
 * (-1: no refusal waits to be confirmed).
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('reengagement.email_recent_outcomes', '');
        $this->migrator->add('reengagement.email_refusal_deliveries', -1);
    }

    public function down(): void
    {
        $this->migrator->delete('reengagement.email_recent_outcomes');
        $this->migrator->delete('reengagement.email_refusal_deliveries');
    }
};
