<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\StockDocumentStatus;
use App\Exceptions\SalesException;
use App\Filament\Resources\OrderReturns\Pages\ViewOrderReturn;
use App\Models\AdminAuditEntry;
use App\Services\Returns\ReturnService;
use App\Settings\B2bSettings;
use App\Support\Money;
use Livewire\Livewire;

require_once __DIR__.'/../../../Support/returns.php';
require_once __DIR__.'/../../../Support/credit.php';

/*
 * RT-09, CR-08: cancelling a posted return makes the goods owed again, so it keeps the credit limit.
 */

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    returnsOn();
    creditOn();
    $this->customer = makeCustomer();
    $this->account = creditAccount($this->customer, '1000.00');
    $this->product = sellable(['base_price' => '600.00', 'stock_qty' => 10]);
    $this->order = placeOnCredit($this->customer, $this->product);
    $this->order->forceFill(['status' => OrderStatus::Completed, 'completed_at' => now()])->save();
    $this->return = returned($this->order->refresh(), [0 => 1]);
    // What the return freed is used by another order.
    $this->other = fn (string $price) => placeOnCredit($this->customer, sellable(['base_price' => $price]));
    $this->poster = staffWith(['orders.view', 'returns.view', 'returns.post']);
});

function cancelReturnAs(object $test, $user, string $reason = 'Проведён по ошибке'): void
{
    app(ReturnService::class)->cancel($test->return->id, $reason, $test->return->refresh()->version, $user);
}

it('refuses the cancellation that raises the debt above the limit and changes nothing (RT-09, CR-08)', function (): void {
    ($this->other)('900.00');
    $stock = $this->product->refresh()->stock_qty;

    expect(fn () => cancelReturnAs($this, $this->poster))->toThrow(SalesException::class, __('b2b.credit.errors.over_forbidden'));

    expect($this->return->refresh()->status)->toBe(StockDocumentStatus::Posted)
        ->and($this->product->refresh()->stock_qty)->toBe($stock)
        ->and($this->order->refresh()->returned_amount)->toBe('600.00')
        ->and(creditFigures($this->account)->debt)->toBe(90000);
});

it('lets it through with credit.override, the reason of the cancellation journalled (CR-08)', function (): void {
    ($this->other)('900.00');
    $stock = $this->product->refresh()->stock_qty;

    cancelReturnAs($this, staffWith(['orders.view', 'returns.view', 'returns.post', 'credit.override']));

    expect($this->return->refresh()->status)->toBe(StockDocumentStatus::Cancelled)
        ->and($this->product->refresh()->stock_qty)->toBe($stock - 1)
        ->and(creditFigures($this->account)->debt)->toBe(150000)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::CreditLimitOverridden->value)->sole()->data['reason'])->toBe('Проведён по ошибке');
});

it('needs no right while the debt stays within the limit (CR-08)', function (): void {
    ($this->other)('400.00');

    cancelReturnAs($this, $this->poster);

    expect(creditFigures($this->account)->debt)->toBe(100000)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::CreditLimitOverridden->value)->exists())->toBeFalse();
});

it('checks nothing while deferred payment is off (CR-01)', function (): void {
    ($this->other)('900.00');
    $b2b = app(B2bSettings::class);
    $b2b->credit_enabled = false;
    $b2b->save();

    cancelReturnAs($this, $this->poster);

    expect($this->return->refresh()->status)->toBe(StockDocumentStatus::Cancelled);
});

it('says in the confirmation that the limit will be exceeded (CR-08)', function (): void {
    $this->actingAs(returnAdmin());
    $page = fn () => Livewire::test(ViewOrderReturn::class, ['record' => $this->return->getRouteKey()])->mountAction('cancelReturn');
    $warning = __('b2b.credit.editor_over', ['amount' => Money::format(50000)]);

    $page()->assertMountedActionModalDontSee('Долг превысит лимит');
    ($this->other)('900.00');
    $page()->assertMountedActionModalSee($warning);
});
