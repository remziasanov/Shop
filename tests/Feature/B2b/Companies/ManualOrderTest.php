<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Jobs\SendCompanyOrderNotices;
use App\Mail\CompanyOrderMail;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Settings\B2bSettings;
use App\Support\Money;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

require_once __DIR__.'/../../../Support/manual_order.php';
require_once __DIR__.'/../../../Support/credit.php';

/*
 * CO-05, CR-08, DO-02: a staff member places an order for a company of the customer.
 */

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    sales(['min_order_amount' => 0]);
    manualOrders();
    companiesOn();
    $wholesale = CustomerGroup::factory()->create(['name' => 'Опт', 'default_discount_percent' => '10.00']);
    $this->manager = makeCustomer(['email' => 'chief@example.com', 'customer_group_id' => $wholesale->id]);
    $this->buyer = makeCustomer(['email' => 'buyer@example.com']);
    $this->company = companyOf($this->manager, ['name' => 'ООО «Ромашка»', 'inn' => '7707083893']);
    addMember($this->company, $this->buyer, CompanyRole::Buyer);
    $this->product = sellable(['base_price' => '1000.00']);
    $this->admin = User::factory()->admin()->create();
});

it('takes the group, the payer and the company account of the chosen company (CO-05, CO-06, CR-08)', function (): void {
    creditOn();
    $account = creditAccount($this->company, '5000.00');
    $data = manualData([manualItem($this->product)], [
        'customerId' => $this->buyer->id, 'companyId' => $this->company->id, 'paymentMethod' => '@credit',
    ]);

    $order = createManual($data, $this->admin);

    expect($order->customer_company_id)->toBe($this->company->id)
        ->and($order->payer_snapshot['company']['inn'])->toBe('7707083893')
        ->and($order->customer_group_name)->toBe('Опт')
        ->and($order->items->first()->price)->toBe('900.00')
        ->and($order->credit_account_id)->toBe($account->id);
});

it('places «as themselves» without a payer company and refuses a company that is not theirs (CO-05)', function (): void {
    $order = createManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id]), $this->admin);

    expect($order->customer_company_id)->toBeNull()->and($order->payer_snapshot)->toBe(['company' => null])
        ->and($order->items->first()->price)->toBe('1000.00');

    $foreign = companyOf(makeCustomer());
    expect(fn () => createManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id, 'companyId' => $foreign->id]), $this->admin))
        ->toThrow(SalesException::class, __('b2b.companies.errors.unavailable'));
});

it('offers «Покупает как» in the form only to members while companies are on (CO-05)', function (): void {
    $this->actingAs($this->admin);
    $this->buyer->forceFill(['active_company_id' => $this->company->id])->save();

    $page = Livewire::test(CreateOrder::class)->fillForm(['buyer_mode' => 'existing', 'customer_id' => $this->buyer->id]);
    $page->assertFormFieldVisible('company_id')->assertFormSet(['company_id' => $this->company->id]);

    Livewire::test(CreateOrder::class)->fillForm(['buyer_mode' => 'existing', 'customer_id' => makeCustomer()->id])->assertFormFieldHidden('company_id');

    $settings = app(B2bSettings::class);
    $settings->companies_enabled = false;
    $settings->save();
    Livewire::test(CreateOrder::class)->fillForm(['buyer_mode' => 'existing', 'customer_id' => $this->buyer->id])->assertFormFieldHidden('company_id');
    expect(fn () => app(OrderEditor::class)->previewManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id, 'companyId' => $this->company->id]), $this->admin))
        ->toThrow(SalesException::class);
});

it('writes to the subscribed head about a manual order of a buyer, whatever «Уведомить покупателя» says (CO-11)', function (bool $notify): void {
    Mail::fake();
    memberOf($this->company, $this->manager)->update(['notify_on_orders' => true]);

    $order = createManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id, 'companyId' => $this->company->id, 'notifyCustomer' => $notify]), $this->admin);

    Mail::assertSent(CompanyOrderMail::class, fn (CompanyOrderMail $mail): bool => $mail->hasTo($this->manager->email) && $mail->number === $order->number);
    Mail::assertSentTimes(CompanyOrderMail::class, 1);
})->with([true, false]);

it('writes nothing about a personal manual order or without a subscription (CO-11)', function (): void {
    Mail::fake();
    createManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id, 'companyId' => $this->company->id]), $this->admin);
    memberOf($this->company, $this->manager)->update(['notify_on_orders' => true]);
    createManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id]), $this->admin);

    Mail::assertNotSent(CompanyOrderMail::class);
});

it('refuses a company while companies are off and queues nothing about it (CO-11, NF-173)', function (): void {
    companiesOn(['companies_enabled' => false]);
    Queue::fake();

    expect(fn () => createManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id, 'companyId' => $this->company->id]), $this->admin))
        ->toThrow(SalesException::class, __('b2b.companies.errors.unavailable'));
    Queue::assertNotPushed(SendCompanyOrderNotices::class);
});

/** Makes the buyer's limit of one order; the price of the company is 900 ₽ a piece. */
function buyerLimit(object $test, ?string $limit, bool $strict = false): array
{
    memberOf($test->company, $test->buyer)->update(['order_limit' => $limit]);
    companiesOn(['company_order_limit_manual' => $strict]);

    return ['customerId' => $test->buyer->id, 'companyId' => $test->company->id];
}

it('only warns about a sum above the buyer limit while the setting is off (CO-08)', function (): void {
    $data = manualData([manualItem($this->product, 2)], buyerLimit($this, '1000.00'));
    $warning = __('b2b.companies.staff_limit.warning', ['limit' => Money::format(100000)]);

    expect(app(OrderEditor::class)->previewManual($data, $this->admin)->warnings)->toContain($warning)
        ->and(createManual($data, $this->admin)->total)->toBe('1800.00');
});

it('refuses a manual order above the buyer limit with the setting on and creates nothing (CO-08)', function (): void {
    $data = manualData([manualItem($this->product, 2)], buyerLimit($this, '1000.00', strict: true));
    $message = __('b2b.companies.staff_limit.refused', ['limit' => Money::format(100000)]);
    $stock = $this->product->refresh()->stock_qty;

    expect(fn () => app(OrderEditor::class)->previewManual($data, $this->admin))->toThrow(SalesException::class, $message)
        ->and(fn () => createManual($data, $this->admin))->toThrow(SalesException::class, $message);
    expect(Order::query()->count())->toBe(0)->and($this->product->refresh()->stock_qty)->toBe($stock);

    // Up to the limit, a sum goes through.
    expect(createManual(manualData([manualItem($this->product)], buyerLimit($this, '900.00', strict: true)), $this->admin)->total)->toBe('900.00');
});

it('never limits a head of the company or a buyer without a limit (CO-08)', function (): void {
    memberOf($this->company, $this->manager)->update(['order_limit' => '100.00']);
    buyerLimit($this, null, strict: true);

    createManual(manualData([manualItem($this->product, 2)], ['customerId' => $this->buyer->id, 'companyId' => $this->company->id]), $this->admin);
    createManual(manualData([manualItem($this->product, 2)], ['customerId' => $this->manager->id, 'companyId' => $this->company->id]), $this->admin);

    expect(Order::query()->count())->toBe(2);
});

it('keeps the limit when the editor raises the total, not when it lowers it (CO-08)', function (bool $strict): void {
    $order = createManual(manualData([manualItem($this->product, 3)], buyerLimit($this, null)), $this->admin);
    buyerLimit($this, '1000.00', $strict);
    $item = $order->items->first();
    $edit = fn (int $qty): EditData => new EditData(
        [new EditItem($item->id, $this->product->id, null, $qty, 90000)],
        $order->customer_name, $order->customer_phone, $order->customer_email, $order->delivery_method, null, 0, 0, null, null, false,
    );
    $editor = app(OrderEditor::class);
    $version = fn (): int => (int) $order->refresh()->version;

    // Already above the limit: a smaller sum is not an issue.
    $editor->apply($order->id, $version(), $edit(2), $this->admin);
    expect($order->refresh()->total)->toBe('1800.00');

    $warnings = fn (): array => $editor->preview($order->id, $edit(4), $this->admin)->warnings;
    $save = fn () => $editor->apply($order->id, $version(), $edit(4), $this->admin);

    if ($strict) {
        $message = __('b2b.companies.staff_limit.refused', ['limit' => Money::format(100000)]);
        expect($warnings)->toThrow(SalesException::class, $message)->and($save)->toThrow(SalesException::class, $message)
            ->and($order->refresh()->total)->toBe('1800.00');
    } else {
        expect($warnings())->toContain(__('b2b.companies.staff_limit.warning', ['limit' => Money::format(100000)]));
        $save();
        expect($order->refresh()->total)->toBe('3600.00');
    }
})->with([false, true]);

it('keeps the limit for an order made from an inquiry of a buyer (CO-08)', function (bool $strict): void {
    buyerLimit($this, '1000.00', $strict);
    $inquiry = Order::factory()->inquiry()->create(['customer_id' => $this->buyer->id, 'customer_company_id' => $this->company->id]);
    $form = new EditData(
        [new EditItem(null, $this->product->id, null, 2)],
        $inquiry->customer_name, $inquiry->customer_phone, $inquiry->customer_email, 'Самовывоз', null, 0, 0, null, null, false,
    );
    $editor = app(OrderEditor::class);
    $create = fn () => $editor->createFromInquiry($inquiry->refresh(), (int) $inquiry->version, $form, $this->admin);

    if ($strict) {
        $message = __('b2b.companies.staff_limit.refused', ['limit' => Money::format(100000)]);
        expect(fn () => $editor->previewNewOrder($inquiry->refresh(), $form, $this->admin))->toThrow(SalesException::class, $message)
            ->and($create)->toThrow(SalesException::class, $message)
            ->and(Order::query()->count())->toBe(1);
    } else {
        expect($editor->previewNewOrder($inquiry->refresh(), $form, $this->admin)->warnings)
            ->toContain(__('b2b.companies.staff_limit.warning', ['limit' => Money::format(100000)]))
            ->and($create()->customer_company_id)->toBe($this->company->id);
    }
})->with([false, true]);
