<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Exceptions\SalesException;
use App\Filament\Pages\Debts;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\AdminAuditEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\B2b\Credit\CreditAccounts;
use App\Services\B2b\Credit\CreditService;
use App\Services\B2b\Credit\DebtsExport;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\OrderPdfRenderer;
use App\Services\Export\OrdersExporter;
use App\Services\Orders\OrderService;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

require_once __DIR__.'/../../../Support/returns.php';

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    creditOn();
});

/** A staff member with exactly these rights. */
function creditStaff(string ...$permissions): User
{
    return staffWith(['orders.view', 'orders.update', 'orders.edit_items', 'orders.create', 'customers.view', ...$permissions]);
}

it('saves the terms from the customer card with the journal of old and new values (CR-02, CR-08)', function (): void {
    $customer = makeCustomer();
    $this->actingAs(User::factory()->admin()->create());
    $page = fn () => Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()]);

    $page()->callAction('credit_terms', ['credit_limit' => '5000.50', 'term_days' => 14, 'is_active' => true])->assertHasNoActionErrors()->assertSee(__('b2b.credit.title'));
    $page()->callAction('credit_terms', ['credit_limit' => '7000', 'term_days' => 14, 'is_active' => true]);
    $account = CreditAccounts::find($customer);

    expect($account->credit_limit)->toBe('7000.00');
    $entries = AdminAuditEntry::query()->where('action', AuditAction::CreditAccountChanged->value)->orderBy('id')->get();
    expect($entries)->toHaveCount(2)->and($entries[1]->data['changes'])->toBe(['credit_limit' => ['5000.50', '7000.00']]);

    $page()->callAction('credit_terms', ['credit_limit' => '-1', 'term_days' => 400])->assertHasActionErrors(['credit_limit', 'term_days']);
});

it('needs credit.manage to change and credit.view to see (NF-174)', function (): void {
    $customer = makeCustomer();
    creditAccount($customer);
    $viewer = creditStaff('credit.view');
    $this->actingAs($viewer);

    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])->assertActionHidden('credit_terms')->assertSee(__('b2b.credit.title'));
    expect(Debts::canAccess())->toBeTrue()
        ->and(fn () => app(CreditAccounts::class)->save($viewer, $customer, ['credit_limit' => '1', 'term_days' => 1]))->toThrow(AuthorizationException::class);

    $this->actingAs(creditStaff());
    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])->assertDontSee(__('b2b.credit.title'));
    $this->get('/admin/debts')->assertForbidden();
});

it('shows the company terms only while companies are on (CR-02)', function (): void {
    companiesOn();
    $company = companyOf(makeCustomer());
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])
        ->callAction('credit_terms', ['credit_limit' => '100', 'term_days' => 5, 'is_active' => true])->assertHasNoActionErrors();
    expect(CreditAccounts::find($company)?->term_days)->toBe(5);

    companiesOn(['companies_enabled' => false]);
    Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])->assertActionHidden('credit_terms')->assertDontSee(__('b2b.credit.title'));
});

it('lists the debtors, the overdue first, and exports them with a guard against formulas (CR-08, NF-177)', function (): void {
    $first = makeCustomer(['name' => '=1+1']);
    $second = makeCustomer();
    $quiet = makeCustomer();
    $a = creditAccount($first);
    $b = creditAccount($second);
    $c = creditAccount($quiet);
    placeOnCredit($first, sellable(['base_price' => '100.00']));
    placeOnCredit($second, sellable(['base_price' => '50.00']))->forceFill(['payment_due_at' => '2027-02-01'])->save();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(Debts::class)->assertCanSeeTableRecords([$b, $a], inOrder: true)->assertCanNotSeeTableRecords([$c]);

    $path = (string) tempnam(sys_get_temp_dir(), 'debts');
    app(DebtsExport::class)->export(Debts::debtors()->orderByDesc('sums.overdue'), $path);
    $rows = [];
    $reader = new Reader;
    $reader->open($path);
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }
    $reader->close();

    expect($rows)->toHaveCount(3)->and($rows[2][0])->toBe("'=1+1");
});

it('filters the orders list and exports the columns (CR-08)', function (): void {
    $customer = makeCustomer();
    creditAccount($customer, '100000.00');
    $plain = Order::factory()->create();
    $late = placeOnCredit($customer, sellable());
    $later = placeOnCredit($customer, sellable());
    $late->forceFill(['payment_due_at' => '2027-02-01'])->save();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ListOrders::class)->filterTable('credit', true)->assertCanSeeTableRecords([$late, $later])->assertCanNotSeeTableRecords([$plain]);
    Livewire::test(ListOrders::class)->filterTable('credit_overdue', true)->assertCanSeeTableRecords([$late])->assertCanNotSeeTableRecords([$later, $plain]);

    $path = (string) tempnam(sys_get_temp_dir(), 'orders');
    app(OrdersExporter::class)->export(['credit' => true], $path);
    $rows = returnsXlsx($path);
    $sheet = reset($rows);
    expect($sheet[0])->toContain('Отсрочка', 'Оплатить до')->and($sheet[1])->toContain('01.02.2027');
});

it('switches the method in the editor under the limit and clears it back (CR-04, CR-08)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer, '1000.00', 10);
    $order = editableOrder([[sellable(['base_price' => '800.00']), 1]], attributes: ['customer_id' => $customer->id, 'payment_method' => 'Наличными при получении']);

    saveEdit($order, editData($order, ['paymentMethod' => CreditService::KEY]));
    expect($order->refresh()->credit_account_id)->toBe($account->id)->and($order->credit_term_days)->toBe(10)
        ->and($order->payment_method)->toBe('Оплата с отсрочкой (10 дней)')
        ->and(creditFigures($account)->debt)->toBe(80000);

    saveEdit($order, editData($order, ['paymentMethod' => 'nalicnymi-pri-polucenii']));
    expect($order->refresh()->credit_account_id)->toBeNull()->and($order->credit_term_days)->toBeNull()
        ->and($order->payment_method)->toBe('Наличными при получении')->and(creditFigures($account)->debt)->toBe(0);
});

it('needs credit.override and a reason to go above the limit in the editor (CR-08)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer, '1000.00');
    $product = sellable(['base_price' => '800.00']);
    $order = placeOnCredit($customer, $product);
    $plain = creditStaff();
    $boss = creditStaff('credit.override');

    // A smaller sum and an unchanged one need nothing.
    saveEdit($order, editData($order, ['managerComment' => 'x']), $plain);

    expect(fn () => saveEdit($order, withQty($order, $product, 2), $plain))->toThrow(SalesException::class, 'нужно право');
    expect(fn () => saveEdit($order, withQty($order, $product, 2), $boss))->toThrow(SalesException::class, 'причину');
    expect($order->items()->first()->qty)->toBe(1)->and($product->refresh()->stock_qty)->toBe(9);

    saveEdit($order, withQty($order, $product, 2)->with(['creditReason' => 'Постоянный клиент']), $boss);
    expect(creditFigures($account)->debt)->toBe(160000)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::CreditLimitOverridden->value)->sole()->data['reason'])->toBe('Постоянный клиент');

    // The switch into the method is under the same rule: the order cannot enter the limit past the check.
    $other = editableOrder([[sellable(['base_price' => '1.00']), 1]], attributes: ['customer_id' => $customer->id]);
    expect(fn () => saveEdit($other, editData($other, ['paymentMethod' => CreditService::KEY]), $plain))->toThrow(SalesException::class);
    expect($other->refresh()->credit_account_id)->toBeNull();
});

it('offers the method in the editor and in a manual order only to a buyer with terms (CR-08)', function (): void {
    $customer = makeCustomer();
    creditAccount($customer, '100000.00', 10);
    $order = editableOrder([[sellable(), 1]], attributes: ['customer_id' => $customer->id]);
    $other = editableOrder([[sellable(), 1]]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])->assertFormFieldVisible('payment_method');
    Livewire::test(EditOrderContents::class, ['record' => $other->getRouteKey()])->assertFormFieldHidden('payment_method');
    manualOrders();
    Livewire::test(CreateOrder::class)->fillForm(['buyer_mode' => 'existing', 'customer_id' => $customer->id])
        ->assertFormFieldExists('payment_method', checkFieldUsing: fn (Select $field): bool => in_array('Оплата с отсрочкой (10 дней)', $field->getOptions(), true));

    $item = manualItem(sellable(['base_price' => '500.00']));
    $made = createManual(manualData([$item], ['customerId' => $customer->id, 'paymentMethod' => CreditService::KEY]), $admin);
    expect($made->credit_account_id)->not->toBeNull()->and($made->payment_method)->toBe('Оплата с отсрочкой (10 дней)');

    expect(fn () => createManual(manualData([manualItem(sellable())], ['paymentMethod' => CreditService::KEY]), $admin))->toThrow(SalesException::class);
});

it('refuses a manual order above the limit without the right and takes back its stock (CR-08)', function (): void {
    manualOrders();
    $customer = makeCustomer();
    creditAccount($customer, '100.00');
    $product = sellable(['base_price' => '500.00']);
    $data = manualData([manualItem($product)], ['customerId' => $customer->id, 'paymentMethod' => CreditService::KEY]);

    expect(fn () => createManual($data, creditStaff()))->toThrow(SalesException::class)
        ->and(Order::query()->count())->toBe(0)->and($product->refresh()->stock_qty)->toBe(10);

    createManual($data->with(['creditReason' => 'Согласовано']), creditStaff('credit.override'));
    expect(Order::query()->count())->toBe(1);
});

it('shows the term in the card of an order and on the invoice, and moves it (CR-05, CR-07)', function (): void {
    $customer = makeCustomer();
    creditAccount($customer);
    $order = placeOnCredit($customer, sellable());
    $order->forceFill(['payment_due_at' => '2027-03-20'])->save();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertSee('20.03.2027')
        ->callAction('move_due', ['date' => '2027-03-25', 'reason' => 'Счёт выставлен позже'])->assertHasNoActionErrors();
    expect($order->refresh()->payment_due_at->toDateString())->toBe('2027-03-25');

    $html = null;
    View::composer('pdf.document', function ($view) use (&$html): void {
        $html = $view->getData()['creditDue'];
    });
    app(OrderPdfRenderer::class)->document($order->refresh());
    expect($html)->toBe('25.03.2027');
});

it('stops the terms on anonymization and keeps the order as it was (NF-178)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer);
    $order = placeOnCredit($customer, sellable());
    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, editAdmin());
    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, editAdmin());

    expect(app(CustomerAnonymizer::class)->anonymize($customer->refresh()))->toBeTrue()
        ->and($account->refresh()->is_active)->toBeFalse()
        ->and($order->refresh()->credit_account_id)->toBe($account->id);
});

it('shows the account filter of the order list only with credit.view and ignores a crafted value (NF-174)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer);
    $order = placeOnCredit($customer, sellable());
    $plain = Order::factory()->create();

    $this->actingAs(staffWith(['orders.view']));
    $page = Livewire::test(ListOrders::class)->assertTableFilterHidden('credit_account')
        ->set('tableFilters.credit_account.value', $account->id)->assertCanSeeTableRecords([$order, $plain]);
    expect($page->instance()->exportParams())->not->toHaveKey('credit_account_id');

    $this->actingAs(staffWith(['orders.view', 'credit.view']));
    $page = Livewire::test(ListOrders::class)->assertTableFilterVisible('credit_account')
        ->set('tableFilters.credit_account.value', $account->id)
        ->assertCanSeeTableRecords([$order])->assertCanNotSeeTableRecords([$plain]);
    expect($page->instance()->exportParams()['credit_account_id'])->toBe($account->id);
});

it('names a company account in the filter only with companies.view, searched with a limit (CR-08, CO-09)', function (): void {
    companiesOn();
    $personal = creditAccount(makeCustomer(['name' => 'Щукарёв Личный']));
    $company = companyOf(makeCustomer(['name' => 'Руководитель']), ['name' => 'ООО «Щит-Долг»']);
    $account = creditAccount($company);
    foreach (range(1, 55) as $i) {
        creditAccount(makeCustomer(['email' => "many{$i}@example.com"]));
    }

    $filter = function (array $permissions) {
        $this->actingAs(staffWith(['orders.view', ...$permissions]));

        return Livewire::test(ListOrders::class)->instance()->getTable()->getFilter('credit_account');
    };

    $limited = $filter(['credit.view']);
    $neutral = 'Счёт компании №'.$account->id;
    expect($limited->getSearchResultsUsingCallback()('Щит-'))->toBe([])
        ->and($limited->getSearchResultsUsingCallback()(''))->toHaveCount(50)
        ->and($limited->getSearchResultsUsingCallback()('Щукарёв'))->toBe([$personal->id => 'Щукарёв Личный'])
        ->and($limited->getOptionLabelUsingCallback()($account->id))->toBe($neutral);

    $full = $filter(['credit.view', 'companies.view']);
    expect($full->getSearchResultsUsingCallback()('Щит-'))->toBe([$account->id => 'ООО «Щит-Долг»'])
        ->and($full->getOptionLabelUsingCallback()($account->id))->toBe('ООО «Щит-Долг»');
});

it('lets a company order shrink but not grow without the right while companies are off (CR-02, CR-08)', function (): void {
    companiesOn();
    $owner = makeCustomer();
    $company = companyOf($owner);
    $account = creditAccount($company, '5000.00');
    $owner->refresh()->forceFill(['active_company_id' => $company->id])->save();
    $product = sellable(['base_price' => '700.00', 'stock_qty' => 50]);
    $order = placeOnCredit($owner->refresh(), $product, 2);
    expect($order->credit_account_id)->toBe($account->id);

    companiesOn(['companies_enabled' => false]);
    $plain = staffWith(['orders.view', 'orders.update', 'orders.edit_items']);

    expect(fn () => saveEdit($order, withQty($order, $product, 3), $plain))->toThrow(SalesException::class, 'Превышен лимит')
        ->and(app(CreditService::class)->exceeds($account->refresh(), $order->id, 140000))->not->toBeNull();
    saveEdit($order, withQty($order, $product, 1), $plain);
    expect($order->refresh()->total)->toBe('700.00');

    $allowed = staffWith(['orders.view', 'orders.update', 'orders.edit_items', 'credit.override']);
    saveEdit($order, withQty($order, $product, 3)->with(['creditReason' => 'Компании выключены временно']), $allowed);
    expect($order->refresh()->total)->toBe('2100.00');
});

it('links the debtors to their cards and orders only for staff who may open them (CR-08, NF-174)', function (): void {
    companiesOn();
    $person = makeCustomer();
    $owner = makeCustomer();
    $company = companyOf($owner);
    $personal = creditAccount($person);
    $companyAccount = creditAccount($company);
    placeOnCredit($person, sellable(['base_price' => '100.00']));
    $owner->forceFill(['active_company_id' => $company->id])->save();
    placeOnCredit($owner->refresh(), sellable(['base_price' => '200.00']));
    $customerCard = CustomerResource::getUrl('view', ['record' => $person->id]);
    $companyCard = CompanyResource::getUrl('view', ['record' => $company->id]);

    $this->actingAs(staffWith(['credit.view']));
    Livewire::test(Debts::class)
        ->assertCanSeeTableRecords([$personal, $companyAccount])
        ->assertDontSeeHtml($customerCard)
        ->assertDontSeeHtml($companyCard)
        ->assertTableActionHidden('orders', $personal);

    $this->actingAs(staffWith(['credit.view', 'customers.view', 'companies.view', 'orders.view']));
    Livewire::test(Debts::class)
        ->assertSeeHtml($customerCard)
        ->assertSeeHtml($companyCard)
        ->assertTableActionVisible('orders', $personal);
});
