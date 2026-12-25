<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Enums\PromoType;
use App\Enums\ReturnDisposition;
use App\Enums\ReturnState;
use App\Enums\StockDocumentStatus;
use App\Enums\StockMovementReason;
use App\Exceptions\ReturnException;
use App\Exceptions\SalesException;
use App\Exceptions\StaleDocumentException;
use App\Exceptions\StockOperationException;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderDiscount;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\StockMovement;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentSummary;
use App\Services\Returns\RefundMark;
use App\Services\Returns\ReturnService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;

require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/customers.php';

beforeEach(fn () => returnsOn());

it('refuses everything while returns are off, also a draft made before (RT-01)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $draft = draftReturn($order, [0 => 1]);
    warehouse(['returns_enabled' => false]);
    $admin = returnAdmin();

    expect(fn () => draftReturn($order, [0 => 1], user: $admin))->toThrow(AuthorizationException::class)
        ->and(fn () => postReturn($draft, $admin))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ReturnService::class)->delete($draft->id, $draft->version, $admin))->toThrow(AuthorizationException::class)
        ->and($draft->fresh()->status)->toBe(StockDocumentStatus::Draft);
});

it('checks each right on the server, always with orders.view (RT-01, NF-107)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $preparer = staffWith(['orders.view', 'returns.view', 'returns.create']);
    $draft = draftReturn($order, [0 => 1], user: $preparer);

    expect(fn () => postReturn($draft, $preparer))->toThrow(AuthorizationException::class)
        ->and(fn () => draftReturn($order, [0 => 1], user: staffWith(['returns.create', 'returns.view'])))->toThrow(AuthorizationException::class);

    $posted = postReturn($draft, staffWith(['orders.view', 'returns.view', 'returns.post']));

    expect($posted->status)->toBe(StockDocumentStatus::Posted)
        ->and(fn () => app(ReturnService::class)->cancel($posted->id, 'Ошибка', $posted->version, $preparer))->toThrow(AuthorizationException::class);
});

it('is made only for a completed order or a picked up reservation (RT-02)', function (OrderType $type, OrderStatus $status, bool $allowed): void {
    $order = soldOrder([[sellable(), 1, '100.00']], ['type' => $type, 'status' => $status]);

    if ($allowed) {
        expect(draftReturn($order, [0 => 1])->number)->toStartWith('ВЗ-');
    } else {
        expect(fn () => draftReturn($order, [0 => 1]))->toThrow(ReturnException::class, __('returns.errors.status'));
        expect(app(ReturnService::class)->blockReason($order))->toBe(__('returns.blocked.status'));
    }
})->with([
    [OrderType::Order, OrderStatus::Completed, true],
    [OrderType::Reservation, OrderStatus::Completed, true],
    [OrderType::Order, OrderStatus::Confirmed, false],
    [OrderType::Order, OrderStatus::Cancelled, false],
    [OrderType::Reservation, OrderStatus::Reserved, false],
]);

it('keeps the status, completed_at and history and sets the return axis (RT-07)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00'], [sellable(), 1, '50.00']]);
    $completed = $order->completed_at;
    $history = $order->statusHistory()->count();

    returned($order, [0 => 1]);
    $order->refresh();

    expect($order->return_state)->toBe(ReturnState::Partial)
        ->and($order->returned_amount)->toBe('100.00')
        ->and($order->status)->toBe(OrderStatus::Completed)
        ->and($order->completed_at->toDateTimeString())->toBe($completed->toDateTimeString())
        ->and($order->statusHistory()->count())->toBe($history)
        ->and($order->items->first()->returned_qty)->toBe(1);

    returned($order, [0 => 1, 1 => 1]);

    expect($order->refresh()->return_state)->toBe(ReturnState::Full)
        ->and($order->returned_amount)->toBe('250.00')
        ->and(app(ReturnService::class)->blockReason($order->load('items')))->toBe(__('returns.blocked.nothing_left'));
});

it('enforces the limits when a draft is saved and again when it is posted (RT-05)', function (): void {
    $order = soldOrder([[sellable(), 3, '100.00']]);
    $first = draftReturn($order, [0 => 1]);
    $second = draftReturn($order, [0 => 3]);

    expect(fn () => draftReturn($order, [0 => 4]))->toThrow(ReturnException::class);
    postReturn($first);

    expect(fn () => postReturn($second))->toThrow(ReturnException::class, __('returns.errors.over', ['name' => $order->items->first()->displayName(), 'available' => 2]))
        ->and($order->items()->first()->returned_qty)->toBe(1)
        ->and($second->fresh()->status)->toBe(StockDocumentStatus::Draft);
});

it('refuses a position of another order, a line twice and an empty draft (NF-111)', function (): void {
    $order = soldOrder([[sellable(), 1, '100.00']]);
    $other = soldOrder([[sellable(), 1, '100.00']]);
    $service = app(ReturnService::class);
    $foreign = $other->items->first()->id;
    $own = $order->items->first()->id;

    expect(fn () => $service->create($order->id, ['reason' => 'defect', 'lines' => [['order_item_id' => $foreign, 'qty' => 1]]], returnAdmin()))
        ->toThrow(ReturnException::class, __('returns.errors.unit'))
        ->and(fn () => $service->create($order->id, ['reason' => 'defect', 'lines' => [['order_item_id' => $own, 'qty' => 1], ['order_item_id' => $own, 'qty' => 1]]], returnAdmin()))
        ->toThrow(ReturnException::class)
        ->and(fn () => draftReturn($order, [0 => 0]))->toThrow(ReturnException::class, __('returns.errors.empty'))
        ->and(fn () => draftReturn($order, [0 => 1], ['reason' => 'other']))->toThrow(ReturnException::class, __('returns.errors.comment_required'))
        ->and(OrderReturn::query()->count())->toBe(0);
});

it('takes the default action from the reason (RT-04)', function (string $reason, ReturnDisposition $expected): void {
    $order = soldOrder([[sellable(), 1, '100.00']]);

    expect(draftReturn($order, [0 => 1], ['reason' => $reason, 'reason_comment' => 'x'])->items->first()->disposition)->toBe($expected);
})->with([
    ['not_suitable', ReturnDisposition::Restock], ['wrong_item', ReturnDisposition::Restock],
    ['defect', ReturnDisposition::WriteOff], ['damaged', ReturnDisposition::WriteOff], ['other', ReturnDisposition::Restock],
]);

it('puts goods back with a journal row and writes nothing for a write off (RT-08)', function (): void {
    $restocked = sellable(['stock_qty' => 5]);
    $written = sellable(['stock_qty' => 5]);
    $order = soldOrder([[$restocked, 2, '100.00'], [$written, 1, '100.00']]);

    $return = returned($order, [0 => 2, 1 => ['qty' => 1, 'disposition' => 'write_off']]);

    expect($restocked->refresh()->stock_qty)->toBe(7)
        ->and($written->refresh()->stock_qty)->toBe(5)
        ->and($return->items->pluck('restocked_qty')->all())->toBe([2, 0])
        ->and(StockMovement::query()->where('source_type', 'return')->where('source_id', $return->id)->count())->toBe(1);

    $movement = StockMovement::query()->where('source_type', 'return')->firstOrFail();
    expect([$movement->reason, $movement->source_number])->toBe([StockMovementReason::CustomerReturn, $return->number]);
});

it('restocks a variant and the whole quantity of a backorder line (RT-08)', function (): void {
    $card = variantCard([], $size = optionWith('Размер', ['M']));
    $variant = variantOf($card, [$size->values()->firstOrFail()], ['stock_qty' => 0]);
    $order = soldOrder([]);
    OrderItem::factory()->forVariant($variant, 3)->create(['order_id' => $order->id, 'variant_label' => 'Размер: M', 'stock_applied_qty' => 1]);
    $order->forceFill(['items_total' => $order->items()->sum('total'), 'total' => $order->items()->sum('total')])->save();

    returned($order, [0 => 3]);

    expect($variant->refresh()->stock_qty)->toBe(3)
        ->and($card->refresh()->stock_qty)->toBe(3)
        ->and($order->items()->first()->stock_applied_qty)->toBe(1);
});

it('leaves an untracked unit alone and writes off a deleted product (RT-05, RT-08)', function (): void {
    $untracked = sellable(['stock_qty' => null]);
    $deleted = sellable(['stock_qty' => 4]);
    $order = soldOrder([[$untracked, 1, '100.00'], [$deleted, 1, '100.00']]);
    $deleted->delete();

    expect(fn () => draftReturn($order, [1 => ['qty' => 1, 'disposition' => 'restock']]))->toThrow(ReturnException::class);

    $return = draftReturn($order, [0 => 1, 1 => 1]);
    expect($return->items->pluck('disposition')->all())->toBe([ReturnDisposition::Restock, ReturnDisposition::WriteOff])
        ->and(app(ReturnService::class)->preview($return)['lines'][0]['warnings'])->toContain(__('returns.warnings.untracked'));

    $posted = postReturn($return);

    expect($posted->items->pluck('restocked_qty')->all())->toBe([0, 0])
        ->and($untracked->refresh()->stock_qty)->toBeNull();
});

it('cancels a posted return and takes the restocked goods back (RT-09)', function (): void {
    $product = sellable(['stock_qty' => 0]);
    $order = soldOrder([[$product, 2, '100.00']]);
    $return = returned($order, [0 => 2]);
    $admin = returnAdmin();
    $version = $order->refresh()->version;

    $cancelled = app(ReturnService::class)->cancel($return->id, 'Ошибка ввода', $return->version, $admin);

    expect($cancelled->status)->toBe(StockDocumentStatus::Cancelled)
        ->and($product->refresh()->stock_qty)->toBe(0)
        ->and($order->refresh()->return_state)->toBe(ReturnState::None)
        ->and($order->returned_amount)->toBe('0.00')
        ->and($order->version)->toBe($version + 1)
        ->and($order->items->first()->returned_qty)->toBe(0)
        ->and(StockMovement::query()->latest('id')->first()->reason)->toBe(StockMovementReason::ReturnCancelled)
        ->and(fn () => app(ReturnService::class)->cancel($return->id, 'ещё', $cancelled->version, $admin))->toThrow(ReturnException::class);
});

it('refuses to cancel as a whole when the goods are sold again (RT-09)', function (): void {
    $product = sellable(['stock_qty' => 0]);
    $other = sellable(['stock_qty' => 0]);
    $order = soldOrder([[$product, 2, '100.00'], [$other, 1, '100.00']]);
    $return = returned($order, [0 => 2, 1 => 1]);
    $product->forceFill(['stock_qty' => 1])->save();

    expect(fn () => app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->version, returnAdmin()))->toThrow(StockOperationException::class)
        ->and($other->refresh()->stock_qty)->toBe(1)
        ->and($return->fresh()->status)->toBe(StockDocumentStatus::Posted)
        ->and($order->refresh()->return_state)->toBe(ReturnState::Full);
});

it('refuses a stale order or document version and a second posting (RT-06)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $draft = draftReturn($order, [0 => 1]);
    $service = app(ReturnService::class);

    expect(fn () => $service->post($draft->id, $order->version + 1, $draft->version, returnAdmin()))->toThrow(StaleDocumentException::class)
        ->and(fn () => $service->post($draft->id, $order->version, $draft->version + 1, returnAdmin()))->toThrow(StaleDocumentException::class);

    $posted = postReturn($draft);

    expect(fn () => postReturn($posted))->toThrow(ReturnException::class, __('returns.errors.not_draft'))
        ->and(fn () => $service->update($posted->id, ['reason' => 'defect'], $posted->version, returnAdmin()))->toThrow(AuthorizationException::class);
});

it('counts the paid amount of a line without discounts, with a promo code and with a manual one (RT-10)', function (array $attributes, string $expected): void {
    $order = soldOrder([[sellable(), 2, '1000.00', ['promo_discount' => $attributes['line_promo'] ?? '0.00', 'auto_discount' => $attributes['line_auto'] ?? '0.00']]], array_diff_key($attributes, ['line_promo' => 1, 'line_auto' => 1]));

    expect(draftReturn($order, [0 => 1])->goods_amount)->toBe($expected);
})->with([
    'none' => [[], '1000.00'],
    'promo' => [['promo_discount' => '200.00', 'line_promo' => '200.00'], '900.00'],
    'auto' => [['auto_discount' => '300.00', 'line_auto' => '300.00'], '850.00'],
    'manual' => [['manual_discount' => '100.00'], '950.00'],
]);

it('averages the «2+1» discount of an automatic rule and leaves the discounts alone (RT-10, RT-18)', function (): void {
    $order = soldOrder([[sellable(), 3, '1000.00', ['auto_discount' => '1000.00']]], ['auto_discount' => '1000.00']);
    OrderDiscount::factory()->create(['order_id' => $order->id, 'name' => '2+1', 'amount' => '1000.00']);

    $return = returned($order, [0 => 1]);

    expect($return->goods_amount)->toBe('666.66')
        ->and($order->refresh()->auto_discount)->toBe('1000.00')
        ->and($order->items->first()->auto_discount)->toBe('1000.00')
        ->and(app(ReturnService::class)->preview(draftReturn($order, [0 => 1]))['applied'])->toContain('2+1');
});

it('gives the last unit the remaining kopecks and adds up to the goods of the order (RT-10)', function (): void {
    $order = soldOrder([[sellable(), 3, '33.34'], [sellable(), 1, '10.00']], ['manual_discount' => '10.00']);
    $first = returned($order, [0 => 1]);
    $second = returned($order, [0 => 1]);
    $third = returned($order, [0 => 1, 1 => 1]);

    $goods = bcsub(bcsub($order->items_total, $order->manual_discount, 2), '0.00', 2);
    $sum = bcadd(bcadd($first->goods_amount, $second->goods_amount, 2), $third->goods_amount, 2);

    expect($sum)->toBe($goods)
        ->and($order->refresh()->returned_amount)->toBe($order->total)
        ->and($order->return_state)->toBe(ReturnState::Full);
});

it('refuses an amount that is not a single value, without an error page', function (): void {
    $order = soldOrder([[sellable(), 2, '1000.00']]);

    expect(fn () => draftReturn($order, [0 => ['qty' => 1, 'amount' => ['900']]]))->toThrow(ReturnException::class);
});

it('lowers an amount only with orders.edit_prices, never raises it and does not carry the cut over (RT-10)', function (): void {
    $order = soldOrder([[sellable(), 2, '1000.00']]);
    $without = staffWith(['orders.view', 'returns.view', 'returns.create']);

    expect(fn () => draftReturn($order, [0 => ['qty' => 1, 'amount' => '900']], user: $without))->toThrow(AuthorizationException::class)
        ->and(fn () => draftReturn($order, [0 => ['qty' => 1, 'amount' => '1000.01']]))->toThrow(ReturnException::class);

    $draft = draftReturn($order, [0 => ['qty' => 1, 'amount' => '700']]);
    // Saving again without the right keeps the cut that is already there.
    $kept = app(ReturnService::class)->update($draft->id, ['reason' => 'defect', 'lines' => [['order_item_id' => $order->items->first()->id, 'qty' => 1, 'amount' => '700']]], $draft->version, $without);
    expect($kept->goods_amount)->toBe('700.00');

    postReturn($kept);

    expect(returned($order, [0 => 1])->goods_amount)->toBe('1000.00');
});

it('takes the calculation of the moment of posting for a line that was not reduced', function (): void {
    $order = soldOrder([[sellable(), 3, '10.01']], ['manual_discount' => '0.02']);
    $later = draftReturn($order, [0 => 1]);
    returned($order, [0 => 2]);

    $posted = postReturn($later);

    expect(bcadd($posted->goods_amount, (string) OrderReturn::query()->whereKeyNot($posted->id)->first()->goods_amount, 2))->toBe('30.01');
});

it('returns a delivery price within what is left of it and the order total (RT-11)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']], ['delivery_price' => '300.00']);

    expect(fn () => draftReturn($order, [0 => 1], ['delivery_refund' => '300.01']))->toThrow(ReturnException::class);
    $first = returned($order, [0 => 1], ['delivery_refund' => '200']);

    expect($first->refund_amount)->toBe('300.00')
        ->and(fn () => draftReturn($order, [0 => 1], ['delivery_refund' => '150']))->toThrow(ReturnException::class);

    $second = returned($order, [0 => 1], ['delivery_refund' => '100']);
    expect($order->refresh()->returned_amount)->toBe('500.00')->and($second->refund_amount)->toBe('200.00');
});

it('computes the payment status from the total less the returns (RT-12)', function (): void {
    payments();
    $admin = returnAdmin();
    $order = soldOrder([[sellable(), 5, '1000.00']]);
    pay($order, 5000, $admin);

    returned($order, [0 => 1], user: $admin);
    $order->refresh();

    expect($order->payment_status)->toBe(PaymentStatus::Paid)
        ->and(PaymentSummary::of($order)->overpaid())->toBe(100000)
        ->and(PaymentSummary::of($order)->total)->toBe(400000);

    refundOf($order, 1000, $admin);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid)->and(PaymentSummary::of($order)->overpaid())->toBe(0);

    returned($order, [0 => 4], user: $admin);
    refundOf($order, 4000, $admin);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Refunded);

    $unpaid = soldOrder([[sellable(), 1, '100.00']]);
    returned($unpaid, [0 => 1], user: $admin);
    $unpaid->refresh();
    expect($unpaid->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and(PaymentSummary::of($unpaid)->total)->toBe(0)
        ->and(PaymentSummary::of($unpaid)->notRequired())->toBeFalse()
        ->and(PaymentSummary::acceptsPayments($unpaid))->toBeFalse();

    $partial = soldOrder([[sellable(), 2, '100.00']]);
    pay($partial, 50, $admin);
    returned($partial, [0 => 1], user: $admin);
    expect($partial->refresh()->payment_status)->toBe(PaymentStatus::Partial);
});

it('marks the money returned at posting or later and blocks the cancel while it stands (RT-09, RT-13)', function (): void {
    payments();
    $admin = returnAdmin();
    $order = soldOrder([[sellable(), 3, '100.00']]);
    pay($order, 300, $admin);

    $return = draftReturn($order->refresh(), [0 => 1], user: $admin);
    $posted = postReturn($return, $admin, new RefundMark(method: 'Наличные'));
    $payment = OrderPayment::query()->where('kind', PaymentKind::Refund->value)->firstOrFail();

    expect($posted->refund_payment_id)->toBe($payment->id)
        ->and($payment->amount)->toBe('100.00')
        ->and($payment->method)->toBe('Наличные')
        ->and($payment->comment)->toBe(__('returns.refund_comment', ['number' => $posted->number]))
        ->and(AdminAuditEntry::query()->where('action', AuditAction::OrderPaymentRefunded->value)->firstOrFail()->data['return'])->toBe($posted->number)
        ->and(fn () => app(ReturnService::class)->cancel($posted->id, 'x', $posted->version, $admin))->toThrow(ReturnException::class, __('returns.errors.refund_active'))
        ->and(fn () => app(ReturnService::class)->markRefunded($posted->id, $posted->version, new RefundMark, $admin))->toThrow(ReturnException::class, __('returns.errors.already_refunded'));

    voidOf($order->refresh(), $payment, actor: $admin);
    expect($posted->fresh()->activeRefund())->toBeNull();

    // Without `orders.payment` the money cannot be marked.
    expect(fn () => app(ReturnService::class)->markRefunded($posted->id, $posted->version, new RefundMark, staffWith(['orders.view', 'returns.view'])))
        ->toThrow(AuthorizationException::class);
    $marked = app(ReturnService::class)->markRefunded($posted->id, $posted->version, new RefundMark, $admin);
    expect($marked->fresh()->activeRefund()?->amount)->toBe('100.00');
});

it('refunds at most what was paid and nothing when nothing was (RT-13)', function (): void {
    payments();
    $admin = returnAdmin();
    $order = soldOrder([[sellable(), 2, '100.00']]);
    pay($order, 60, $admin);

    $return = draftReturn($order->refresh(), [0 => 2], user: $admin);
    $posted = postReturn($return, $admin, new RefundMark);
    expect($posted->activeRefund()?->amount)->toBe('60.00');

    $free = draftReturn($other = soldOrder([[sellable(), 1, '100.00']]), [0 => 1], user: $admin);
    expect(fn () => postReturn($free, $admin, new RefundMark))->toThrow(SalesException::class, __('returns.errors.nothing_to_refund'))
        ->and($free->fresh()->status)->toBe(StockDocumentStatus::Draft)
        ->and($other->refresh()->return_state)->toBe(ReturnState::None);
});

it('releases the promo code only for a full return with the setting on (RT-17)', function (bool $setting, bool $full, int $usage): void {
    returnsOn(['returns_release_promo' => $setting]);
    $code = PromoCode::factory()->create(['code' => 'SPRING10', 'type' => PromoType::Percent, 'usage_count' => 1]);
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $order->forceFill(['promo_code_id' => $code->id, 'promo_code' => 'SPRING10'])->save();
    PromoRedemption::query()->create(['promo_code_id' => $code->id, 'order_id' => $order->id, 'customer_hash' => 'x', 'discount_amount' => '10.00']);

    $return = returned($order, [0 => $full ? 2 : 1]);

    expect($code->refresh()->usage_count)->toBe($usage);

    if ($setting && $full) {
        app(ReturnService::class)->cancel($return->id, 'x', $return->version, returnAdmin());
        expect($code->refresh()->usage_count)->toBe(0);
    }
})->with([[true, true, 0], [false, true, 1], [true, false, 1]]);

it('refuses to delete an order with a posted return and removes drafts with the order (RT-21, RT-25)', function (): void {
    $admin = returnAdmin();
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $posted = returned($order, [0 => 1], user: $admin);

    expect(fn () => app(OrderService::class)->delete($order->refresh(), $admin))->toThrow(ReturnException::class)
        ->and(Order::query()->find($order->id))->not->toBeNull();

    $draftOnly = soldOrder([[sellable(), 1, '100.00']]);
    $draft = draftReturn($draftOnly, [0 => 1], user: $admin);
    app(OrderService::class)->delete($draftOnly, $admin);

    expect(OrderReturn::query()->find($draft->id))->toBeNull()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::OrderReturnDeleted->value)->count())->toBe(1);
});

it('journals posting, cancelling and deleting with numbers, amounts and units only (RT-25)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $return = returned($order, [0 => 2], ['reason_comment' => 'Иван недоволен']);
    app(ReturnService::class)->cancel($return->id, 'Ошибся Иван', $return->version, returnAdmin());

    $entry = AdminAuditEntry::query()->where('action', AuditAction::OrderReturnPosted->value)->firstOrFail();
    expect($entry->data)->toMatchArray(['number' => $order->number, 'return' => $return->number, 'amount' => '200.00', 'restocked' => 2, 'written_off' => 0])
        ->and(AdminAuditEntry::query()->where('action', AuditAction::OrderReturnCancelled->value)->count())->toBe(1)
        ->and(AdminAuditEntry::query()->get()->toJson())->not->toContain('Иван')
        ->and(StockMovement::query()->whereNotNull('comment')->pluck('comment')->implode(' '))->not->toContain('Иван');
});

it('wipes the free text of returns when the account is anonymized, keeping the figures (RT-24)', function (): void {
    $customer = Customer::factory()->create();
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $order->forceFill(['customer_id' => $customer->id])->save();
    $return = returned($order, [0 => 1], ['reason' => 'other', 'reason_comment' => 'Звонил Пётр']);
    $admin = returnAdmin();
    app(ReturnService::class)->cancel($return->id, 'Пётр ошибся', $return->version, $admin);
    $amount = $return->refund_amount;

    app(CustomerAnonymizer::class)->anonymize($customer);

    $wiped = $return->fresh();
    expect([$wiped->reason_comment, $wiped->cancel_reason, $wiped->refund_amount, $wiped->reason->value])->toBe([null, null, $amount, 'other'])
        ->and(OrderChange::query()->where('order_id', $order->id)->where('field', 'return_cancel_reason')->value('new_value'))->toBeNull();
});

it('shows in the preview the refusal of a reduced amount that is above the calculation now (RT-06)', function (): void {
    $order = soldOrder([[sellable(), 3, '10.00']]);
    $draft = draftReturn($order, [0 => ['qty' => 1, 'amount' => '9']]);
    // The calculation became lower than the lowered amount.
    $order->forceFill(['manual_discount' => '15.00'])->save();

    $message = __('returns.errors.amount_over', ['name' => $order->items->first()->displayName(), 'amount' => Money::format(500)]);

    expect(app(ReturnService::class)->preview($draft)['lines'][0]['warnings'])->toContain($message)
        ->and(fn () => postReturn($draft))->toThrow(ReturnException::class, $message);
});

it('refuses an amount with more than two decimals instead of rounding it (RT-10)', function (string $amount): void {
    $order = soldOrder([[sellable(), 1, '100.00']]);

    expect(fn () => draftReturn($order, [0 => ['qty' => 1, 'amount' => $amount]]))->toThrow(ReturnException::class, __('returns.errors.amount'));
})->with(['99.999', '99,995', '1 0.000']);
