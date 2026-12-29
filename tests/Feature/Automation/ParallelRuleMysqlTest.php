<?php

declare(strict_types=1);

use App\Enums\AutomationTrigger;
use App\Models\Order;
use App\Models\User;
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
