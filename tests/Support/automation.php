<?php

declare(strict_types=1);

use App\Enums\AutomationTrigger;
use App\Enums\TagKind;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Tag;
use App\Services\Automation\AutomationRuleIndex;
use App\Settings\IntegrationSettings;

/**
 * Tags and rules switched on.
 *
 * @param  array<string, mixed>  $values
 */
function automationOn(array $values = []): IntegrationSettings
{
    $settings = app(IntegrationSettings::class);

    foreach (array_merge(['tags_enabled' => true, 'automation_enabled' => true, 'automation_seen' => true], $values) as $name => $value) {
        $settings->{$name} = $value;
    }

    $settings->save();
    AutomationRuleIndex::forget();

    return $settings;
}

/**
 * An active rule, written as the service would store it.
 *
 * @param  array<string, mixed>  $conditions
 * @param  list<array<string, mixed>>  $actions
 * @param  array<string, mixed>  $attributes
 */
function automationRule(AutomationTrigger $trigger, array $actions, array $conditions = [], array $attributes = []): AutomationRule
{
    $rule = AutomationRule::factory()->make();
    $rule->forceFill($attributes + ['trigger' => $trigger, 'conditions' => $conditions, 'actions' => $actions, 'is_active' => true])->save();

    return $rule;
}

function orderTag(string $name = 'Крупный'): Tag
{
    return Tag::factory()->create(['kind' => TagKind::Order, 'name' => $name]);
}

function customerTag(string $name = 'Опт: новый'): Tag
{
    return Tag::factory()->create(['kind' => TagKind::Customer, 'name' => $name]);
}

/** The run of a rule for a subject. */
function runOf(AutomationRule $rule, ?int $subjectId = null): ?AutomationRun
{
    return AutomationRun::query()->where('automation_rule_id', $rule->id)->when($subjectId !== null, fn ($query) => $query->where('subject_id', $subjectId))->orderBy('id')->first();
}
