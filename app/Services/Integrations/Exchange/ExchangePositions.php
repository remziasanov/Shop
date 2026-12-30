<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Settings\IntegrationSettings;
use Closure;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

/**
 * IX-09: the positions of the order export live among the integration settings, but the program moves them, not the
 * administrator. They are written value by value under the lock of their rows: saving the settings object writes the
 * whole group and would undo what was changed since it was read, on either side.
 */
final class ExchangePositions
{
    public const NAMES = ['exchange_orders_api_cursor', 'exchange_orders_api_read_at', 'exchange_orders_cursor'];

    /**
     * @param  Closure(array<string, mixed> $current): (array<string, mixed>|null)  $change  the values to write, by
     *                                                                                       name; null writes nothing
     */
    public function move(Closure $change): void
    {
        DB::transaction(function () use ($change): void {
            $values = $change($this->locked());

            if ($values === null) {
                return;
            }

            SettingsRepositoryFactory::create(IntegrationSettings::repository())
                ->updatePropertiesPayload(IntegrationSettings::group(), $values);
            DB::afterCommit(fn () => $this->recache());
        });
    }

    /**
     * Puts the stored positions into a settings object that is about to be saved as a whole, and keeps their rows locked
     * until then. Call inside a transaction.
     */
    public function keep(IntegrationSettings $settings): void
    {
        foreach ($this->locked() as $name => $value) {
            $settings->{$name} = $value;
        }
    }

    /**
     * @return array<string, mixed> the stored values by name
     */
    private function locked(): array
    {
        return DB::table('settings')->where('group', IntegrationSettings::group())->whereIn('name', self::NAMES)
            ->orderBy('name')->lockForUpdate()->pluck('payload', 'name')
            ->map(fn (mixed $payload): mixed => json_decode((string) $payload, true))->all();
    }

    /**
     * As the package does after a save: only the cached copy of this group is replaced, the other groups stay.
     */
    private function recache(): void
    {
        $settings = app(IntegrationSettings::class)->refresh();
        $cache = app(SettingsCacheFactory::class)->build(IntegrationSettings::repository());

        if ($cache->isEnabled()) {
            $cache->put($settings);
        }
    }
}
