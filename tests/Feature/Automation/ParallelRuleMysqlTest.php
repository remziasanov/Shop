<?php

declare(strict_types=1);

use App\Enums\AutomationTrigger;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\User;
use App\Services\Automation\RuleActions;
use App\Services\Automation\RuleRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/payments.php';

/**
 * NF-180: two rules jobs in two processes and two MySQL connections. The fixtures are committed and the database is
 * rebuilt at the end; SQLite has no row locks.
 */
function startRuleWorker(int $ruleId, Order $order): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'automation', (string) $ruleId, (string) $order->id, 'order_created', 'created'], base_path());
    $process->setTimeout(60);
    $process->start();

    return $process;
}

beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('gives two orders processed at once different managers, «по очереди» (AR-04, NF-180)', function (): void {
    automationOn();
    desk(['manager_field_enabled' => true]);
    [$first, $second] = User::factory()->count(2)->create()->all();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$first->id, $second->id]]]);
    [$one, $two] = Order::factory()->order()->count(2)->create()->all();

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(RuleRunner::class)->run($rule->id, AutomationTrigger::OrderCreated, 'order', $one->id, 'created');

    $child = startRuleWorker($rule->id, $two);
    usleep(1_500_000);
    // The child waits for the rule row held by this transaction.
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getErrorOutput())->toBe('')
        ->and(Order::query()->find($one->id)->manager_id)->toBe($first->id)
        ->and(Order::query()->find($two->id)->manager_id)->toBe($second->id);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('runs the actions once when the same job runs twice at once (AR-05, NF-180)', function (): void {
    automationOn();
    $tag = orderTag();
    desk(['manager_field_enabled' => true]);
    $users = User::factory()->count(2)->create()->all();
    $rule = automationRule(AutomationTrigger::OrderCreated, [
        ['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$users[0]->id, $users[1]->id]],
        ['type' => 'add_tag', 'tag_id' => $tag->id],
    ]);
    $order = Order::factory()->order()->create();

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(RuleRunner::class)->run($rule->id, AutomationTrigger::OrderCreated, 'order', $order->id, 'created');

    $child = startRuleWorker($rule->id, $order);
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getErrorOutput())->toBe('')
        ->and($rule->refresh()->fired_count)->toBe(1)
        ->and($rule->round_robin_cursor)->toBe($users[0]->id)
        ->and(DB::table('automation_runs')->count())->toBe(1)
        ->and(DB::table('order_tag')->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

/*
 * The two cases above would pass without the locks of an action: the lock of the hourly limit, taken on the same rule row
 * and held by the transaction of this test, also makes the second job wait. A run whose first action is done already
 * (a job that died half way) skips the limit, so only the locks before each action stand between two jobs.
 */

/** A run of the rule for the order that stopped after its first action. */
function halfDoneRun(AutomationRule $rule, Order $order): AutomationRun
{
    return AutomationRun::query()->create([
        'automation_rule_id' => $rule->id, 'subject_type' => 'order', 'subject_id' => $order->id, 'event_key' => 'created', 'event' => $rule->trigger,
        'results' => [RuleActions::outcome('add_tag', RuleActions::DONE, 'ok')], 'created_at' => now(),
    ]);
}

/** @return array{0: AutomationRule, 1: list<User>} a rule whose second action assigns a manager «по очереди» */
function tagThenTurns(): array
{
    automationOn();
    desk(['manager_field_enabled' => true]);
    $users = User::factory()->count(2)->create()->all();
    $rule = automationRule(AutomationTrigger::OrderCreated, [
        ['type' => 'add_tag', 'tag_id' => orderTag()->id],
        ['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$users[0]->id, $users[1]->id]],
    ]);

    return [$rule, $users];
}

it('reads the turn «по очереди» under the lock of the rule (AR-04, NF-180)', function (): void {
    [$rule, $users] = tagThenTurns();
    [$one, $two] = Order::factory()->order()->count(2)->create()->all();
    halfDoneRun($rule, $one);
    $waiting = halfDoneRun($rule, $two);

    DB::commit();
    $this->committedFixtures = true;

    // Any lock of the rule row also stops the second job at its claim (the foreign key of the run), so the job is first
    // held after the claim: a second connection locks its run row until the first order has taken its turn.
    config(['database.connections.hold' => config('database.connections.'.DB::getDefaultConnection())]);
    $hold = DB::connection('hold');
    $hold->beginTransaction();
    $hold->table('automation_runs')->where('id', $waiting->id)->lockForUpdate()->first();

    $child = startRuleWorker($rule->id, $two);
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    DB::beginTransaction();
    app(RuleRunner::class)->run($rule->id, AutomationTrigger::OrderCreated, 'order', $one->id, 'created');
    $hold->commit();
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();
    DB::purge('hold');

    expect($child->getErrorOutput())->toBe('')
        ->and(Order::query()->find($one->id)->manager_id)->toBe($users[0]->id)
        ->and(Order::query()->find($two->id)->manager_id)->toBe($users[1]->id);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('runs an action once when two retries continue a half done run at once (AR-05, NF-180)', function (): void {
    [$rule, $users] = tagThenTurns();
    $order = Order::factory()->order()->create();
    $run = halfDoneRun($rule, $order);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    AutomationRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

    $child = startRuleWorker($rule->id, $order);
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    app(RuleRunner::class)->run($rule->id, AutomationTrigger::OrderCreated, 'order', $order->id, 'created');

    DB::commit();
    $child->wait();

    expect($child->getErrorOutput())->toBe('')
        ->and($rule->refresh()->round_robin_cursor)->toBe($users[0]->id)
        ->and($rule->fired_count)->toBe(1)
        ->and(Order::query()->find($order->id)->manager_id)->toBe($users[0]->id);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
