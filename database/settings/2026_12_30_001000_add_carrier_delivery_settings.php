<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * DL-04, DL-07, DL-09, PP-08: the settings of the delivery services (part 2 of stage 32). Keys are empty: a migration
 * never writes a key, a contract or an address (NF-126, NF-131).
 */
return new class extends SettingsMigration
{
    private const CARRIERS = ['cdek', 'pochta', 'boxberry', 'yandex', 'fake'];

    public function up(): void
    {
        foreach ($this->values() as $name => $value) {
            $this->migrator->add('delivery.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->values()) as $name) {
            $this->migrator->delete('delivery.'.$name);
        }
    }

    /** @return array<string, mixed> */
    private function values(): array
    {
        $values = ['quote_cache_hours' => 6, 'handling_days' => 1, 'pickup_map_key' => null, 'fake_enabled' => false, 'policy_updated' => false];

        foreach (self::CARRIERS as $code) {
            $values += [
                $code.'_config' => [],
                $code.'_secrets' => null,
                $code.'_check' => null,
                $code.'_unverified_accepted' => false,
            ];
        }

        return $values;
    }
};
