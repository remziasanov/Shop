<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationTrigger;
use App\Models\AutomationRule;
use Illuminate\Support\Facades\Cache;

/**
 * The active rules, cached so that an event without a rule costs no query (NF-176). Forgotten on every change of a rule.
 */
final class AutomationRuleIndex
{
    public const KEY = 'automation.rules';

    private const TTL_SECONDS = 3600;

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /**
     * Active rules of an event that are not paused.
     *
     * @return list<array{id: int, trigger: string, conditions: array<string, mixed>, paused_until: int|null}>
     */
    public function of(AutomationTrigger $trigger): array
    {
        $all = Cache::remember(self::KEY, self::TTL_SECONDS, static fn (): array => array_values(AutomationRule::query()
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
