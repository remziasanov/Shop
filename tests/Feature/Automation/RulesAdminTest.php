<?php

declare(strict_types=1);

use App\Enums\AutomationTrigger;
use App\Enums\CheckStatus;
use App\Enums\OrderStatus;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\Automation\AutomationRules\Pages\CreateAutomationRule;
use App\Filament\Resources\Automation\AutomationRules\Pages\EditAutomationRule;
use App\Filament\Resources\Automation\AutomationRules\Pages\ListAutomationRules;
use App\Filament\Resources\Automation\AutomationRuns\Pages\ListAutomationRuns;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Services\Automation\AutomationRules;
use App\Services\Automation\RuleRunner;
use App\Services\Demo\DemoAutomationSeeder;
use App\Services\System\EnvironmentChecker;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/payments.php';

beforeEach(function (): void {
    automationOn();
});

function automationRuleData(array $actions, array $extra = []): array
{
    return $extra + ['name' => 'Правило', 'trigger' => 'order_created', 'conditions' => [], 'actions' => $actions, 'is_active' => true];
}

it('needs automation_rules.manage and the right of every action (AR-08, RB-08)', function (): void {
    $tag = orderTag();
    $service = app(AutomationRules::class);
    $editor = staffWith(['automation_rules.manage']);
    $data = automationRuleData([['type' => 'add_tag', 'tag_id' => $tag->id]]);

    expect(fn () => $service->create(staffWith(['orders.update']), $data))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->create($editor, $data))->toThrow(ValidationException::class)
        ->and(AutomationRule::query()->count())->toBe(0);

    $full = staffWith(['automation_rules.manage', 'orders.update']);
    $rule = $service->create($full, $data);

    // Switching on needs the rights again, switching off does not.
    $service->setActive($editor, $rule, false);
    expect(fn () => $service->setActive($editor, $rule, true))->toThrow(ValidationException::class)
        ->and($service->authorLacksRights($rule))->toBeFalse();

    $full->forceFill(['is_active' => false])->save();
    expect($service->authorLacksRights($rule->refresh()))->toBeTrue();
});

it('asks webhooks.manage for a webhook and customers.update for a tag of a customer (AR-08)', function (): void {
    $service = app(AutomationRules::class);
    $endpoint = webhookEndpoint();

    expect($service->requiredPermissions([['type' => 'send_webhook', 'endpoint_id' => $endpoint->id]]))->toBe(['webhooks.manage'])
        ->and($service->requiredPermissions([['type' => 'add_tag', 'tag_id' => customerTag()->id]]))->toBe(['customers.update'])
        ->and($service->requiredPermissions([['type' => 'assign_manager']]))->toBe(['orders.update'])
        ->and($service->requiredPermissions([['type' => 'notify_email']]))->toBe([]);
});

it('refuses an outside address, unknown keys and values that do not fit (AR-04)', function (array $data): void {
    expect(fn () => app(AutomationRules::class)->create(User::factory()->admin()->create(), $data))->toThrow(ValidationException::class);
})->with([
    'an address field' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'shop', 'email' => 'thief@example.com']]),
    'an address as the target' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'thief@example.com']]),
    'addresses instead of staff' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'staff', 'user_ids' => ['thief@example.com']]]),
    'six recipients' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'staff', 'user_ids' => User::factory()->count(6)->create()->modelKeys()]]),
    'unknown action' => fn () => automationRuleData([['type' => 'cancel_order']]),
    'no action' => fn () => automationRuleData([]),
    'six actions' => fn () => automationRuleData(array_fill(0, 6, ['type' => 'notify_email', 'to' => 'shop'])),
    'unknown condition' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'shop']], ['conditions' => ['script' => 'x']]),
    'status event without statuses' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'shop']], ['trigger' => 'order_status_changed']),
    'sum event without a sum' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'shop']], ['trigger' => 'order_total_reached']),
    'long text' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'shop', 'text' => str_repeat('а', 301)]]),
    'unknown variable' => fn () => automationRuleData([['type' => 'notify_email', 'to' => 'shop', 'text' => '{phone}']]),
    'manager for stock' => fn () => automationRuleData([['type' => 'assign_manager', 'mode' => 'user', 'user_id' => User::factory()->create()->id]], ['trigger' => 'low_stock']),
]);

it('holds at most 30 rules (AR-03)', function (): void {
    AutomationRule::factory()->count(30)->create();

    expect(fn () => app(AutomationRules::class)->create(User::factory()->admin()->create(), automationRuleData([['type' => 'notify_email', 'to' => 'shop']])))
        ->toThrow(ValidationException::class);
});

it('creates and edits a rule in the admin form (AR-03)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $tag = orderTag();
    $manager = User::factory()->create();

    Livewire::test(CreateAutomationRule::class)
        ->fillForm([
            'name' => 'Заказ от 50 000 ₽',
            'trigger' => 'order_total_reached',
            'conditions' => ['total_from' => '50000', 'has_company' => 'no'],
            'actions' => [
                ['type' => 'notify_telegram', 'to' => 'chat'],
                ['type' => 'add_tag', 'tag_id' => $tag->id],
                ['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$manager->id]],
            ],
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = AutomationRule::query()->sole();
    expect($rule->conditions)->toBe(['total_from' => '50000.00', 'has_company' => false])
        ->and($rule->actions)->toBe([
            ['type' => 'notify_telegram', 'to' => 'chat'],
            ['type' => 'add_tag', 'tag_id' => $tag->id],
            ['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$manager->id], 'replace' => false],
        ]);

    Livewire::test(EditAutomationRule::class, ['record' => $rule->id])->fillForm(['name' => 'Крупный заказ'])->call('save')->assertHasNoFormErrors();

    expect($rule->refresh()->name)->toBe('Крупный заказ')->and($rule->conditions['has_company'])->toBeFalse()->and($rule->actions)->toHaveCount(3);

    Livewire::test(ListAutomationRules::class)->assertCanSeeTableRecords([$rule]);
    AutomationRun::factory()->create(['automation_rule_id' => $rule->id, 'results' => [['action' => 'add_tag', 'status' => 'done', 'code' => 'tag_added']]]);
    Livewire::test(ListAutomationRuns::class)->assertSee('метка поставлена');
});

it('keeps a tagging rule editable while tags are off (AR-04)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $tag = orderTag();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'add_tag', 'tag_id' => $tag->id]]);
    automationOn(['tags_enabled' => false]);

    Livewire::test(EditAutomationRule::class, ['record' => $rule->id])->fillForm(['name' => 'Переименовано'])->call('save')->assertHasNoFormErrors();

    expect($rule->refresh()->name)->toBe('Переименовано')->and($rule->actions)->toBe([['type' => 'add_tag', 'tag_id' => $tag->id]]);
});

it('offers five ready-made rules, switched off, with their tags (AR-09)', function (): void {
    warehouse(['low_stock_enabled' => true]);
    $this->actingAs(User::factory()->admin()->create());
    expect(app(AutomationRules::class)->availablePresets())->toHaveCount(5);

    Livewire::test(ListAutomationRules::class)->callAction('presets', ['presets' => AutomationRules::PRESETS]);

    expect(AutomationRule::query()->count())->toBe(5)
        ->and(AutomationRule::query()->where('is_active', true)->count())->toBe(0)
        ->and(Tag::query()->pluck('name')->sort()->values()->all())->toEqualCanonicalizing(['Крупный', 'Опт: новый']);

    warehouse(['low_stock_enabled' => false]);
    expect(app(AutomationRules::class)->availablePresets())->not->toContain('low_stock_mail');
});

it('checks a rule on a request and changes nothing (AR-07)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    desk(['manager_field_enabled' => true]);
    $tag = orderTag();
    $manager = User::factory()->create();
    $rule = automationRule(AutomationTrigger::OrderStatusChanged, [
        ['type' => 'add_tag', 'tag_id' => $tag->id], ['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$manager->id]], ['type' => 'notify_email', 'to' => 'shop'],
    ], ['statuses' => ['confirmed']]);
    $order = Order::factory()->order()->status(OrderStatus::Confirmed)->create(['number' => 'Z-777']);
    $other = Order::factory()->order()->create(['number' => 'Z-778']);
    Mail::fake();

    DB::enableQueryLog();
    $result = app(RuleRunner::class)->preview($rule, $order);
    $writes = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/^\s*(insert|update|delete)/i', $query['query']) === 1);
    DB::disableQueryLog();

    expect($result['matched'])->toBeTrue()->and($result['actions'])->toHaveCount(3)->and($writes)->toHaveCount(0)
        ->and(app(RuleRunner::class)->preview($rule, $other)['failed'])->toBe(['statuses']);

    Livewire::test(ListAutomationRules::class)->callTableAction('check', $rule, ['number' => 'Z-777'])->assertNotified();

    expect(AutomationRun::query()->count())->toBe(0)->and($order->tags()->count())->toBe(0)->and($order->refresh()->manager_id)->toBeNull()
        ->and($rule->refresh()->round_robin_cursor)->toBeNull();
    Mail::assertNothingSent();
});

it('shows the rules to automation_rules.view without letting them change anything (NF-174)', function (): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']]);
    $this->actingAs(staffWith(['automation_rules.view']));

    expect(AutomationRuleResource::canViewAny())->toBeTrue()->and(AutomationRuleResource::canCreate())->toBeFalse()->and(AutomationRuleResource::canEdit($rule))->toBeFalse();
    $this->get(AutomationRuleResource::getUrl('index'))->assertOk();

    $this->actingAs(staffWith(['orders.view']));
    $this->get(AutomationRuleResource::getUrl('index'))->assertForbidden();
});

it('warns when the event already has a notice of the shop (AR-10)', function (): void {
    notif();

    expect(app(AutomationRules::class)->duplicatesShopNotice(AutomationTrigger::OrderCreated))->toBeTrue()
        ->and(app(AutomationRules::class)->duplicatesShopNotice(AutomationTrigger::OrderStatusChanged))->toBeFalse();
});

it('adds three demo tags of each kind and two switched off rules, and takes them back (NF-182)', function (): void {
    $seeder = app(DemoAutomationSeeder::class);
    $seeder->run();
    $seeder->run();

    expect(Tag::query()->where('kind', 'order')->count())->toBe(3)
        ->and(Tag::query()->where('kind', 'customer')->count())->toBe(3)
        ->and(AutomationRule::query()->where('is_active', false)->count())->toBe(2);

    $seeder->fresh();

    expect(Tag::query()->count())->toBe(0)->and(AutomationRule::query()->count())->toBe(0);
});

it('names the rules the system switched off in shop:doctor (NF-182)', function (): void {
    automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']], [], ['is_active' => false, 'disabled_reason' => 'failures']);

    $check = collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'automation_rules');

    expect($check?->status)->toBe(CheckStatus::Warning);
});

it('signs the demo rules with an administrator, also on a later run (AR-08, NF-182)', function (): void {
    $seeder = app(DemoAutomationSeeder::class);
    $seeder->run();

    expect(AutomationRule::query()->whereNotNull('created_by_user_id')->count())->toBe(0);

    $admin = User::factory()->admin()->create();
    $seeder->run();

    $rules = AutomationRule::query()->get();

    expect($rules->pluck('created_by_user_id')->unique()->all())->toBe([$admin->id]);

    foreach ($rules as $rule) {
        expect(app(AutomationRules::class)->authorLacksRights($rule))->toBeFalse();
    }
});
