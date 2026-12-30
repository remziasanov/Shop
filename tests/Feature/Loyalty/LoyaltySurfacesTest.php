<?php

declare(strict_types=1);

use App\Enums\ExportType;
use App\Enums\LoyaltyOperation;
use App\Enums\MailTemplateKey;
use App\Exceptions\LoyaltyException;
use App\Filament\Pages\Liabilities;
use App\Filament\Pages\Settings\ManageLoyaltySettings;
use App\Filament\Resources\CustomerGroups\Pages\EditCustomerGroup;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\LoyaltyRelationManager;
use App\Filament\Resources\Orders\OrderResource;
use App\Jobs\SendPointsExpiryReminder;
use App\Mail\PointsExpiringMail;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Export;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Export\LoyaltyExporter;
use App\Services\Loyalty\LoyaltyAdjustments;
use App\Services\Loyalty\LoyaltyLedger;
use App\Services\Loyalty\LoyaltyMaintenance;
use App\Services\Notifications\Templates\MailTemplateCatalog;
use App\Services\Orders\OrderService;
use App\Services\Reports\LoyaltyLiabilities;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use App\Settings\LoyaltySettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/reports.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';
require_once __DIR__.'/../../Support/customers.php';

beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    pointsOn();
});

it('shows the points of the cabinet in at most four queries, without comments (LP-28, NF-151)', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 120);
    completeOrder(buy($customer, cartWith(sellable(['base_price' => '2000.00']))));
    auth('web')->logout();
    signInCustomer($this, $customer);

    DB::enableQueryLog();
    $response = $this->get('/account/bonuses')->assertOk()
        ->assertSee(__('loyalty.cabinet.available', ['count' => 120]))
        ->assertSee(__('loyalty.operation.accrual'))
        ->assertDontSee('Тест');
    $queries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'loyalty_'));
    DB::disableQueryLog();

    expect($queries->count())->toBeLessThanOrEqual(4);
    $this->get('/account')->assertOk()->assertSee(__('loyalty.cabinet.menu', ['count' => 120]));
    $this->post('/account/bonuses/notices', [])->assertRedirect('/account/bonuses');
    expect($customer->refresh()->loyalty_notices)->toBeFalse();
});

it('has no cabinet page while points are off', function (): void {
    pointsOn(['points_enabled' => false]);
    signInCustomer($this, Customer::factory()->create());

    $this->get('/account/bonuses')->assertNotFound();
    $this->get('/account')->assertOk()->assertDontSee('data-bonuses-link', false);
});

it('shows the hints only when switched on (LP-29)', function (): void {
    $product = sellable(['base_price' => '1240.00']);
    $url = '/product/'.$product->slug;

    $this->get($url)->assertOk()->assertDontSee('data-points-card-hint', false);
    pointsOn(['points_show_hints' => true]);
    app()->forgetScopedInstances();
    $this->get($url)->assertOk()->assertSee(trans_choice('loyalty.order.card_hint', 62, ['count' => 62]));
});

it('adjusts the account with the right, the reason and the limit only (LP-30, NF-149)', function (): void {
    pointsOn(['points_manual_max' => 500]);
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    $customer = Customer::factory()->create();
    $service = app(LoyaltyAdjustments::class);

    expect(fn () => $service->adjust($manager, $customer->id, 10, 'Нет'))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->adjust($admin, $customer->id, 501, 'Много'))->toThrow(LoyaltyException::class)
        ->and(fn () => $service->adjust($admin, $customer->id, 10, ' '))->toThrow(LoyaltyException::class)
        ->and(fn () => $service->adjust($admin, $customer->id, -1, 'Нечего'))->toThrow(LoyaltyException::class);

    $this->actingAs($admin);
    Livewire::test(LoyaltyRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
        ->callAction(TestAction::make('adjust')->table(), ['points' => 300, 'reason' => 'Подарок'])
        ->assertHasNoFormErrors();
    expect(pointsAccount($customer)->balance)->toBe(300);

    $this->actingAs($manager);
    Livewire::test(LoyaltyRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
        ->assertActionHidden(TestAction::make('adjust')->table())->assertSee('Подарок');
    expectSoundPoints($customer);
});

it('saves the points tab and the group multiplier within their bounds (NF-148, LP-06)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ManageLoyaltySettings::class)
        ->fillForm(['points_accrual_percent' => '7,5', 'points_spend_limit_percent' => 100])
        ->call('save')->assertHasFormErrors(['points_spend_limit_percent']);
    Livewire::test(ManageLoyaltySettings::class)
        ->fillForm(['points_accrual_percent' => '7.5', 'points_spend_limit_percent' => 50, 'points_expiry_days' => 10])
        ->call('save')->assertHasFormErrors(['points_expiry_days']);
    Livewire::test(ManageLoyaltySettings::class)
        ->fillForm(['points_accrual_percent' => '7.5', 'points_spend_limit_percent' => 50, 'points_expiry_days' => 0])
        ->call('save')->assertHasNoFormErrors();
    app()->forgetScopedInstances();
    expect([app(LoyaltySettings::class)->points_accrual_percent, app(LoyaltySettings::class)->points_spend_limit_percent])->toBe(['7.50', 50]);
});

it('counts the points as a discount in the sales report and in the liabilities (LP-33, D-356)', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $order = buy($customer, cartWith(sellable(['base_price' => '1000.00'])), 100, ['shownPoints' => 100]);
    app(SalesReportBuilder::class)->recalculate($order->created_at->format('Y-m-d'));
    $period = ReportPeriod::make('today', null, null);
    $totals = app(SalesReportQuery::class)->totals($period);

    expect([$totals['goods'], $totals['discount'], $totals['points'], $totals['revenue']])->toBe([90000, 10000, 10000, 90000]);
    $liabilities = app(LoyaltyLiabilities::class)->for($period);
    expect([$liabilities['spent'], $liabilities['adjusted'], $liabilities['balance']])->toBe([100, 100, 0]);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    Livewire::test(Liabilities::class)->assertSee(__('loyalty.liabilities.owed'));
    $export = app(ExportManager::class)->request(ExportType::LoyaltyTransactions, ['from' => now()->format('Y-m-d'), 'to' => now()->format('Y-m-d')], $admin);
    expect(Export::query()->find($export->id)->rows)->toBe(2);
    expect(fn () => app(ExportManager::class)->request(ExportType::LoyaltyTransactions, [], User::factory()->manager()->create()))->toThrow(AuthorizationException::class);
});

it('names the order of expired points in the journal and in its export (LP-30)', function (): void {
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->id]);
    DB::transaction(function () use ($customer, $order): void {
        $ledger = app(LoyaltyLedger::class);
        $book = $ledger->open($customer->id, create: true);
        $ledger->accrue($book, $order->id, 50, 100_000, '5.00', '1.00');
        $ledger->save($book);
    });
    DB::table('loyalty_lots')->update(['activated_at' => now()->subDays(2), 'expires_at' => now()->subDay()]);
    app(LoyaltyMaintenance::class)->run();

    $row = LoyaltyTransaction::query()->where('kind', LoyaltyOperation::Expire->value)->sole();
    expect($row->order_id)->toBeNull();

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    Livewire::test(LoyaltyRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
        ->assertTableColumnStateSet('order_number', $order->number, $row);

    Storage::fake('local');
    $path = tempnam(sys_get_temp_dir(), 'points');
    app(LoyaltyExporter::class)->export(['from' => now()->format('Y-m-d'), 'to' => now()->format('Y-m-d')], $path.'.xlsx');
    $rows = SimpleExcelReader::create($path.'.xlsx')->getRows()->all();
    unlink($path.'.xlsx');
    unlink($path);
    $expired = array_values(array_filter($rows, fn (array $r): bool => $r[__('loyalty.export.columns.operation')] === LoyaltyOperation::Expire->label()));

    expect($expired)->toHaveCount(1)->and(array_values($expired[0])[6])->toBe($order->number);
});

it('reports a broken account in the audit (NF-152)', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();
    DB::table('loyalty_accounts')->update(['balance' => 99]);
    $this->artisan('shop:loyalty', ['--audit' => true])->expectsOutputToContain('customer '.$customer->id)->assertFailed();
});

it('does nothing and asks nothing while points are off (NF-148, NF-151)', function (): void {
    pointsOn(['points_enabled' => false, 'points_used_at' => null]);
    $customer = Customer::factory()->create();
    CustomerGroup::retail();
    $cart = cartWith(sellable());
    app(LoyaltySettings::class)->points_enabled;
    DB::enableQueryLog();

    $order = buy($customer, $cart, 50);
    completeOrder($order);
    app(OrderService::class)->delete($order, User::factory()->admin()->create());
    $this->artisan('shop:loyalty')->assertSuccessful();

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'loyalty_accounts') || str_contains($q['query'], 'loyalty_lots') || str_contains($q['query'], 'loyalty_transactions'))->values()->all())->toBe([])
        ->and(LoyaltyAccount::query()->count())->toBe(0);
});

it('keeps the points queries within the budget (NF-151)', function (): void {
    $count = function (Closure $run): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        // The read of the positions (counted apart by NF-151) only asks whether the account exists.
        $found = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/loyalty_(accounts|lots|transactions)/', $q['query']) === 1
            && preg_match('/from .order_items./', $q['query']) !== 1)->count();
        DB::disableQueryLog();

        return $found;
    };
    $customer = Customer::factory()->create();

    foreach ([30, 30, 30] as $points) {
        givePoints($customer, $points);
    }

    $cart = cartWith(sellable(['base_price' => '1000.00']));
    $order = null;
    // The account, the lots, one update a lot, the journal row and the account.
    expect($count(function () use (&$order, $customer, $cart): void {
        $order = buy($customer, $cart, 90, ['shownPoints' => 90]);
    }))->toBeLessThanOrEqual(4 + 3);
    // The account, a new lot, the journal row and the account.
    expect($count(fn () => completeOrder($order)))->toBeLessThanOrEqual(5);
    // Posting a return: the journal, the account, the lots, two journal rows, the account; plus one update for each of the four touched lots.
    returnsOn();
    $return = draftReturn($order->refresh(), [0 => 1], [], returnAdmin());
    expect($count(fn () => postReturn($return, returnAdmin())))->toBeLessThanOrEqual(6 + 4);
    // The cabinet view of a buyer in the order card and the list: nothing.
    $this->actingAs(User::factory()->admin()->create(), 'web');
    expect($count(fn () => $this->get(OrderResource::getUrl('view', ['record' => $order->uuid]))->assertOk()))->toBe(0);
});

it('keeps goods and offers out of the reminder template (LP-26)', function (): void {
    expect(app(MailTemplateCatalog::class)->variables(MailTemplateKey::PointsExpiring))->toBe(['balance', 'expiring', 'date', 'account_url', 'shop_name', 'shop_phone']);
});

it('saves the multiplier in the group form only while points are on (LP-06)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $group = CustomerGroup::factory()->create();

    Livewire::test(EditCustomerGroup::class, ['record' => $group->getRouteKey()])
        ->fillForm(['loyalty_multiplier' => '11'])->call('save')->assertHasFormErrors(['loyalty_multiplier']);
    Livewire::test(EditCustomerGroup::class, ['record' => $group->getRouteKey()])
        ->fillForm(['loyalty_multiplier' => '2,5'])->call('save')->assertHasNoFormErrors();
    expect($group->refresh()->loyalty_multiplier)->toBe('2.50');

    pointsOn(['points_enabled' => false]);
    Livewire::test(EditCustomerGroup::class, ['record' => $group->getRouteKey()])->assertDontSee(__('loyalty.group.multiplier'))->call('save')->assertHasNoFormErrors();
    expect($group->refresh()->loyalty_multiplier)->toBe('2.50');
});

it('queues one batch of points reminders a day even after the cache is cleared (LP-26)', function (): void {
    pointsOn(['points_expiry_reminder' => true, 'points_expiry_days' => 30]);
    Queue::fake();
    $this->travelTo(now()->setTime(11, 0));
    $first = Customer::factory()->create();
    givePoints($first, 120);
    $this->travel(20)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    Queue::assertPushed(SendPointsExpiryReminder::class, 1);

    // Another customer becomes due the same day: not before tomorrow, whatever the cache holds.
    $second = Customer::factory()->create();
    pointsOn(['points_expiry_days' => 30, 'points_expiry_reminder_days' => 40]);
    givePoints($second, 120);
    Cache::flush();
    app()->forgetScopedInstances();
    $this->artisan('shop:loyalty')->assertSuccessful();
    Queue::assertPushed(SendPointsExpiryReminder::class, 1);

    $this->travel(1)->days();
    app()->forgetScopedInstances();
    $this->artisan('shop:loyalty')->assertSuccessful();
    Queue::assertPushed(SendPointsExpiryReminder::class, 2);
});

it('sends no reminder when the window no longer holds the points (LP-26)', function (): void {
    pointsOn(['points_expiry_reminder' => true, 'points_expiry_days' => 30]);
    $customer = Customer::factory()->create();
    givePoints($customer, 120);

    // 30 days left, the window is 14: a job queued under a wider one sends nothing.
    app()->call([new SendPointsExpiryReminder($customer->id), 'handle']);
    Mail::assertNotSent(PointsExpiringMail::class);

    $this->travel(20)->days();
    app()->call([new SendPointsExpiryReminder($customer->id), 'handle']);
    Mail::assertSent(PointsExpiringMail::class, 1);
});
