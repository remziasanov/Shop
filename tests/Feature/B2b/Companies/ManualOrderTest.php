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
use App\Services\Orders\OrderEditor;
use App\Settings\B2bSettings;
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

it('queues nothing for a manual order while companies are off (CO-11, NF-173)', function (): void {
    companiesOn(['companies_enabled' => false]);
    Queue::fake();

    createManual(manualData([manualItem($this->product)], ['customerId' => $this->buyer->id]), $this->admin);

    Queue::assertNotPushed(SendCompanyOrderNotices::class);
});
