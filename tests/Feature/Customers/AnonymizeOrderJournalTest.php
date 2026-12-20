<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Exceptions\ConcurrentEditException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderChange;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Orders\EditData;
use App\Services\Orders\OrderEditor;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** An order of the customer edited by staff in every contact field. */
function journaledOrder(Customer $customer): Order
{
    $order = editableOrder([[sellable(['stock_qty' => 10]), 1]]);
    $order->forceFill(['customer_id' => $customer->id])->save();
    $order->refresh()->load('items');

    app(OrderEditor::class)->apply($order->id, (int) $order->version, EditData::fromOrder($order)->with([
        'customerName' => 'Пётр Секретный',
        'customerPhone' => '+7 900 555-44-33',
        'customerEmail' => 'secret@example.com',
        'customerComment' => 'позвонить после 18',
        'deliveryAddress' => 'ул. Секретная, 5',
        'managerComment' => 'VIP',
    ]), editManager());

    return $order->refresh();
}

it('erases personal values from the order change journal but keeps the rows (CA-17)', function (): void {
    $customer = Customer::factory()->create();
    $other = Customer::factory()->create();
    $order = journaledOrder($customer);
    $foreign = journaledOrder($other);
    $rows = OrderChange::query()->where('order_id', $order->id)->count();

    expect(OrderChange::query()->where('order_id', $order->id)->where('field', 'customer_phone')->value('new_value'))->toBe('+79005554433');

    app(CustomerAnonymizer::class)->anonymize($customer);

    $personal = ['customer_name', 'customer_phone', 'customer_email', 'customer_comment', 'delivery_address'];
    $changes = OrderChange::query()->where('order_id', $order->id)->get();

    expect($changes)->toHaveCount($rows)
        ->and($changes->whereIn('field', $personal)->pluck('field')->sort()->values()->all())->toBe(collect($personal)->sort()->values()->all())
        ->and($changes->whereIn('field', $personal)->every(fn (OrderChange $c): bool => $c->old_value === null && $c->new_value === null))->toBeTrue()
        ->and($changes->firstWhere('field', 'manager_comment')->new_value)->toBe('VIP')
        ->and(OrderChange::query()->where('order_id', $foreign->id)->where('field', 'customer_phone')->value('new_value'))->toBe('+79005554433');
});

it('erases the journal of a soft-deleted order too', function (): void {
    $customer = Customer::factory()->create();
    $order = journaledOrder($customer);
    $order->delete();

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(OrderChange::query()->where('order_id', $order->id)->where('field', 'customer_email')->value('new_value'))->toBeNull();
});

it('rejects an edit form opened before the anonymization and keeps the wiped contacts (OE-08)', function (): void {
    $customer = Customer::factory()->create();
    $order = journaledOrder($customer);
    $order->load('items');
    $stale = EditData::fromOrder($order);
    $version = (int) $order->version;

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(fn () => app(OrderEditor::class)->apply($order->id, $version, $stale->with(['managerComment' => 'late']), editManager()))
        ->toThrow(ConcurrentEditException::class);

    $order->refresh();
    expect($order->customer_phone)->toBe('')
        ->and($order->customer_email)->toBeNull()
        ->and((int) $order->version)->toBe($version + 1);
});
