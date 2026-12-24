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
        $reasons = [];
        // Read through the migrator; the value is written back as it was.
        $this->migrator->update('warehouse.adjustment_reasons', function (array $value) use (&$reasons): array {
            $reasons = $value;

            return $value;
        });

        // The shop's own spelling of «Другое», or no reason when it is not in the list.
        $other = null;

        foreach ($reasons as $reason) {
            if (mb_strtolower(trim((string) $reason)) === 'другое') {
                $other = (string) $reason;

                break;
            }
        }

        $this->migrator->add('warehouse.adjustment_comment_reason', $other);
    }

    public function down(): void
    {
        $this->migrator->delete('warehouse.adjustment_comment_reason');
    }
};
