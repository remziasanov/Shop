<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';

use App\Enums\AuditAction;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\StockDemand\Pages\ListStockDemand;
use App\Filament\Resources\StockDemand\StockDemandResource;
use App\Filament\Resources\StockSubscriptions\Pages\ListStockSubscriptions;
use App\Filament\Resources\StockSubscriptions\StockSubscriptionResource;
use App\Models\AdminAuditEntry;
use App\Models\Category;
use App\Models\Customer;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\System\Cleanup;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

/**
 * BS-08…BS-10, NF-69: the account block, cleanup, anonymization and «Ожидают поступления».
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
});

describe('«Жду поступления» (BS-09)', function (): void {
    it('lists the own waiting requests and cancels only them', function (): void {
        $customer = Customer::factory()->create(['email' => 'client@example.com']);
        $account = TelegramAccount::factory()->chatStarted()->create();
        $account->forceFill(['customer_id' => $customer->id])->save();
        $size = optionWith('Размер', ['M']);
        $card = variantCard(['name' => 'Футболка'], $size);
        $variant = variantOf($card, [$size->values[0]], ['stock_qty' => 0]);

        $own = bisRequest($card, ['customer_id' => $customer->id, 'email' => $customer->email], $variant);
        $asGuest = bisRequest(sellable(['name' => 'Оставлена гостем']), ['email' => 'CLIENT@example.com']);
        bisRequest(sellable(['name' => 'Отправлена']), ['customer_id' => $customer->id, 'email' => $customer->email, 'notified_at' => now()]);
        $foreign = bisRequest(sellable(['name' => 'Чужая']));
        signInCustomer($this, $customer);

        $this->get(route('customer.notifications'))->assertOk()
            ->assertSee('Жду поступления')->assertSee('Футболка')->assertSee('M')->assertSee('Оставлена гостем')
            ->assertDontSee('Отправлена')->assertDontSee('Чужая');

        $this->post(route('customer.back-in-stock.cancel', $foreign->id))->assertNotFound();
        $this->post(route('customer.back-in-stock.cancel', $own->id))->assertRedirect(route('customer.notifications'));
        $this->post(route('customer.back-in-stock.cancel', $asGuest->id))->assertRedirect();

        expect(StockSubscription::query()->whereKey([$own->id, $asGuest->id])->count())->toBe(0)
            ->and(StockSubscription::query()->whereKey($foreign->id)->exists())->toBeTrue();
    });

    it('shows no block without requests and asks a guest to sign in', function (): void {
        $this->post(route('customer.back-in-stock.cancel', 1))->assertRedirect(route('customer.login'));

        signInCustomer($this, Customer::factory()->create());
        $this->get(route('customer.notifications'))->assertOk()->assertDontSee('data-waiting', false);
    });
});

it('removes closed requests after 30 days and waiting ones after their term (BS-08)', function (): void {
    $keepNotified = StockSubscription::factory()->create(['notified_at' => now()->subDays(29)]);
    $keepWaiting = StockSubscription::factory()->create(['expires_at' => now()->addDay()]);
    StockSubscription::factory()->create(['notified_at' => now()->subDays(31)]);
    StockSubscription::factory()->create(['expires_at' => now()->subMinute()]);

    $summary = app(Cleanup::class)->run(microtime(true) + 45);

    expect($summary['stock_subscriptions'])->toBe(2)
        ->and(array_keys($summary))->toContain('file_cache')
        ->and(StockSubscription::query()->orderBy('id')->pluck('id')->all())->toBe([$keepNotified->id, $keepWaiting->id]);
    $this->artisan('shop:cleanup')->assertSuccessful();
});

it('deletes the requests of a customer by account, address and Telegram on anonymization (NF-69)', function (): void {
    $customer = Customer::factory()->create(['email' => 'client@example.com']);
    $account = TelegramAccount::factory()->chatStarted()->create();
    $account->forceFill(['customer_id' => $customer->id, 'user_id' => User::factory()->create()->id])->save();
    StockSubscription::factory()->create(['customer_id' => $customer->id]);
    StockSubscription::factory()->create(['email' => 'Client@Example.com']);
    // Left in the Mini App before signing in: only the Telegram account ties it to the customer.
    StockSubscription::factory()->telegram($account)->create();
    $other = StockSubscription::factory()->create();

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(StockSubscription::query()->pluck('id')->all())->toBe([$other->id])
        // The Telegram row stays for the staff member, so the cascade alone would not have removed the request.
        ->and(TelegramAccount::query()->whereKey($account->id)->exists())->toBeTrue();
});

describe('«Ожидают поступления» (BS-10, NF-65)', function (): void {
    it('counts the waiting requests per product and variant, filters and sorts', function (): void {
        $this->actingAs(User::factory()->admin()->create());
        $category = Category::factory()->create();
        $popular = sellable(['category_id' => $category->id, 'stock_qty' => 0]);
        $rare = sellable(['stock_qty' => 4]);
        StockSubscription::factory()->count(3)->create(['product_id' => $popular->id]);
        $first = StockSubscription::factory()->create(['product_id' => $rare->id]);
        StockSubscription::factory()->notified()->create(['product_id' => $rare->id]);
        StockSubscription::factory()->create(['product_id' => $rare->id, 'expires_at' => now()->subDay()]);
        $popularRow = StockSubscription::query()->where('product_id', $popular->id)->orderBy('id')->firstOrFail();

        Livewire::test(ListStockDemand::class)
            ->assertCanSeeTableRecords([$popularRow, $first], inOrder: true)
            ->assertCountTableRecords(2)
            ->assertTableColumnStateSet('waiting', 3, $popularRow)
            ->assertTableColumnStateSet('available', '4', $first)
            ->filterTable('in_stock')
            ->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$popularRow])
            ->removeTableFilters()
            ->filterTable('category', $category->id)
            ->assertCanSeeTableRecords([$popularRow])
            ->assertCanNotSeeTableRecords([$first]);
    });

    it('masks the recipient without customers.view and finds by the exact address', function (): void {
        $request = StockSubscription::factory()->create(['email' => 'ivan.petrov@example.com']);
        $other = StockSubscription::factory()->create(['email' => 'anna@example.com']);

        $this->actingAs(staffWith(['stock_subscriptions.view']));
        Livewire::test(ListStockSubscriptions::class)
            ->assertTableColumnStateSet('recipient', 'i***@example.com', $request)
            ->assertDontSee('ivan.petrov@example.com')
            ->searchTable('ivan')
            ->assertCountTableRecords(0)
            ->searchTable('Ivan.Petrov@example.com')
            ->assertCanSeeTableRecords([$request])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableActionHidden('delete', $request)
            ->assertTableActionHidden('delete_recipient', $request);

        $this->actingAs(staffWith(['stock_subscriptions.view', 'customers.view']));
        Livewire::test(ListStockSubscriptions::class)->assertTableColumnStateSet('recipient', 'ivan.petrov@example.com', $request);
    });

    it('deletes one request or all of a recipient with a journal entry without personal data', function (): void {
        $this->actingAs(staffWith(['stock_subscriptions.view', 'stock_subscriptions.delete']));
        $one = StockSubscription::factory()->create();
        $first = StockSubscription::factory()->create(['email' => 'ivan@example.com']);
        StockSubscription::factory()->create(['email' => 'ivan@example.com']);

        Livewire::test(ListStockSubscriptions::class)
            ->callAction(TestAction::make('delete')->table($one))
            ->callAction(TestAction::make('delete_recipient')->table($first));

        expect(StockSubscription::query()->count())->toBe(0);
        $entries = AdminAuditEntry::query()->where('action', AuditAction::StockSubscriptionsDeleted->value)->orderBy('id')->get();
        expect($entries)->toHaveCount(2)
            ->and($entries[1]->data)->toBe(['count' => 2])
            ->and(json_encode($entries->pluck('data')))->not->toContain('ivan');
    });

    it('deletes the selected requests with one journal entry', function (): void {
        $this->actingAs(staffWith(['stock_subscriptions.view', 'stock_subscriptions.delete']));
        $selected = StockSubscription::factory()->count(2)->create();
        $other = StockSubscription::factory()->create();

        Livewire::test(ListStockSubscriptions::class)
            ->selectTableRecords($selected->modelKeys())
            ->callAction(TestAction::make('delete')->table()->bulk());

        expect(StockSubscription::query()->pluck('id')->all())->toBe([$other->id])
            ->and(AdminAuditEntry::query()->where('action', AuditAction::StockSubscriptionsDeleted->value)->sole()->data)->toBe(['count' => 2]);
    });

    it('offers no creation or editing and is closed without the right', function (): void {
        $this->actingAs(staffWith(['stock_subscriptions.view']));
        expect(StockSubscriptionResource::canCreate())->toBeFalse()
            ->and(StockSubscriptionResource::canEdit(StockSubscription::factory()->create()))->toBeFalse()
            ->and(array_keys(StockSubscriptionResource::getPages()))->toBe(['index']);
        $this->get(StockSubscriptionResource::getUrl())->assertOk();
        $this->get(StockDemandResource::getUrl())->assertOk();

        $this->actingAs(staffWith(['products.view']));
        $this->get(StockSubscriptionResource::getUrl())->assertForbidden();
        $this->get(StockDemandResource::getUrl())->assertForbidden();
        Livewire::test(ListProducts::class)->assertTableColumnHidden('stock_subscriptions_count');
    });

    it('shows «Ждут поступления» in the product table, hidden by default', function (): void {
        $this->actingAs(User::factory()->admin()->create());
        $product = sellable();
        StockSubscription::factory()->count(2)->create(['product_id' => $product->id]);
        StockSubscription::factory()->notified()->create(['product_id' => $product->id]);

        $component = Livewire::test(ListProducts::class)->assertTableColumnExists('stock_subscriptions_count');
        expect($component->instance()->getTable()->getColumn('stock_subscriptions_count')?->isToggledHiddenByDefault())->toBeTrue();
        $component->assertTableColumnStateSet('stock_subscriptions_count', 2, $product);
    });
});
