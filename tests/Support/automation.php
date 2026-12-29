<?php

declare(strict_types=1);

use App\Enums\AutomationTrigger;
use App\Enums\TagKind;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Services\Automation\AutomationRuleIndex;
use App\Services\Automation\RuleRunner;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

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

/**
 * NF-180: the cursor of «по очереди» is read under the lock of the rule row. A worker of another process is taken past
 * the hourly limit (which locks the same row for a moment) and held at its run row; then this process assigns the first
 * request and keeps the rule row, and only then the worker goes on to the manager. Without the lock it would read the
 * cursor of before and choose the same person. MySQL only; the fixtures must be committed.
 */
function assertRoundRobinUnderLock(AutomationRule $rule, Order $one, Order $two, User $first, User $second): void
{
    AutomationRun::query()->create([
        'automation_rule_id' => $rule->id, 'event' => $rule->trigger, 'subject_type' => 'order', 'subject_id' => $two->id, 'event_key' => 'created',
        'results' => [], 'created_at' => now(),
    ]);

    config(['database.connections.holder' => config('database.connections.'.config('database.default'))]);
    $holder = DB::connection('holder');
    $holder->beginTransaction();
    $holder->table('automation_runs')->where('id', runOf($rule, $two->id)?->id)->lockForUpdate()->first();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'automation', (string) $rule->id, (string) $two->id, 'order_created', 'created'], base_path());
    $child->setTimeout(60);

    try {
        $child->start();
        waitForStatement('%automation_runs%for update%');

        DB::beginTransaction();
        app(RuleRunner::class)->run($rule->id, AutomationTrigger::OrderCreated, 'order', $one->id, 'created');
        $holder->commit();
        // Waiting for the rule row: to read the cursor (or, without the lock, only to write it).
        waitForStatement('%automation_rules%');
        DB::commit();
        $child->wait();
    } finally {
        $child->stop(0);
        DB::purge('holder');
    }

    expect($child->getErrorOutput())->toBe('')
        ->and($child->getOutput())->toBe('OK')
        ->and(Order::query()->find($one->id)->manager_id)->toBe($first->id)
        ->and(Order::query()->find($two->id)->manager_id)->toBe($second->id)
        ->and($rule->refresh()->round_robin_cursor)->toBe($second->id);
}

/** Until a statement of another MySQL connection like this is running, that is, waiting for a lock. */
function waitForStatement(string $like): void
{
    $deadline = microtime(true) + 30;

    do {
        $found = DB::selectOne('select count(*) as total from information_schema.processlist where id <> connection_id() and db = database() and info like ?', [$like]);

        if ((int) $found->total > 0) {
            return;
        }

        usleep(50_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('No waiting statement like '.$like);
}
