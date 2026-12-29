<?php

declare(strict_types=1);

use App\Enums\AutomationTrigger;
use App\Enums\OrderStatus;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\Automation\AutomationRuns\AutomationRunResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Tags\TagResource;
use App\Models\AutomationRun;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/** Queries and queued jobs of a checkout followed by a status change. */
function automationCheckoutCost(): array
{
    Queue::fake();
    $cart = cartWith(sellable());
    $admin = User::factory()->admin()->create();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, $admin);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [$queries, collect(Queue::pushedJobs())->keys()->all()];
}

it('costs nothing at checkout and on a status change while rules are off (AR-01, AR-11, NF-176)', function (): void {
    app(IntegrationSettings::class)->tags_enabled;
    // The first checkout fills the caches of the shop.
    automationCheckoutCost();
    [$before, $jobs] = automationCheckoutCost();

    automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_telegram', 'to' => 'chat']]);
    [$after, $jobsAfter] = automationCheckoutCost();

    expect($after)->toBe($before)->and($jobsAfter)->toBe($jobs)
        ->and(AutomationRun::query()->count())->toBe(0);
});

it('costs no query when rules are on and none listens to the event (NF-176)', function (): void {
    automationCheckoutCost();
    [$off] = automationCheckoutCost();

    automationOn();
    // The first event fills the cached index.
    app(IntegrationSettings::class)->automation_enabled;
    automationCheckoutCost();
    automationRule(AutomationTrigger::LowStock, [['type' => 'notify_email', 'to' => 'shop']], [], ['is_active' => false]);
    automationCheckoutCost();
    [$on, $jobs] = automationCheckoutCost();

    expect($on)->toBe($off)->and($jobs)->not->toContain('App\Jobs\RunAutomationRule');
});

it('shows no tag column, no sections and no field while everything is off (AR-01, NF-173)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    Order::factory()->create();
    Customer::factory()->create();

    Livewire::test(ListOrders::class)->assertTableColumnHidden('tag_list')->assertTableBulkActionHidden('tags')->assertTableFilterHidden('tags');
    Livewire::test(ListCustomers::class)->assertTableColumnHidden('tag_list')->assertTableBulkActionHidden('tags')->assertTableFilterHidden('tags');

    expect(TagResource::canViewAny())->toBeFalse()
        ->and(AutomationRuleResource::canViewAny())->toBeFalse()
        ->and(AutomationRunResource::canViewAny())->toBeFalse();
});

it('keeps the rule sections after rules were switched off again, once seen (AR-01)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    automationOn(['automation_enabled' => false]);

    expect(AutomationRuleResource::canViewAny())->toBeTrue()->and(AutomationRunResource::canViewAny())->toBeTrue();
});
