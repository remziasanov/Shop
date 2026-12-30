<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationTrigger;
use App\Models\AutomationRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The active rules, cached so that an event without a rule costs no query (NF-176). The entry is named by a version that
 * changes with every change of a rule: a reader that loaded the rows before the change writes under the old version,
 * which nobody reads any more, so it cannot leave a stale list behind.
 */
final class AutomationRuleIndex
{
    public const KEY = 'automation.rules';

    public const VERSION_KEY = 'automation.rules.version';

    private const TTL_SECONDS = 3600;

    /**
     * After the commit of the open transaction (at once without one): changed earlier, another process could cache the
     * old rows under the new version.
     */
    public static function forget(): void
    {
        DB::afterCommit(static fn () => Cache::forever(self::VERSION_KEY, Str::random(12)));
    }

    /** The cache key of the list as it is now. */
    public static function key(): string
    {
        $version = Cache::get(self::VERSION_KEY);

        if (! is_string($version)) {
            // `add` loses to a change that wrote a version meanwhile.
            Cache::add(self::VERSION_KEY, Str::random(12));
            $version = (string) Cache::get(self::VERSION_KEY);
        }

        return self::KEY.'.'.$version;
    }

    /**
     * Active rules of an event that are not paused.
     *
     * @return list<array{id: int, trigger: string, conditions: array<string, mixed>, paused_until: int|null}>
     */
    public function of(AutomationTrigger $trigger): array
    {
        $all = Cache::remember(self::key(), self::TTL_SECONDS, static fn (): array => array_values(AutomationRule::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'trigger', 'conditions', 'paused_until'])
            ->map(static fn (AutomationRule $rule): array => [
                'id' => $rule->id,
                'trigger' => $rule->trigger->value,
                'conditions' => $rule->conditions,
                'paused_until' => $rule->paused_until?->getTimestamp(),
            ])->all()));

        return array_values(array_filter($all, static fn (array $rule): bool => $rule['trigger'] === $trigger->value
            && ($rule['paused_until'] === null || $rule['paused_until'] <= now()->getTimestamp())));
    }
}
