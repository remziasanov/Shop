<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/order_edit.php';
require_once __DIR__.'/../../Support/tracking.php';
require_once __DIR__.'/../../Support/roles.php';

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Filament\Resources\Categories\Pages\CreateCategory;
use App\Filament\Resources\DeliveryZones\Pages\CreateDeliveryZone;
use App\Filament\Resources\DeliveryZones\Pages\ListDeliveryZones;
use App\Filament\Resources\OrderReturns\Pages\CreateOrderReturn;
use App\Filament\Resources\OrderReturns\Pages\ViewOrderReturn;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Resources\StockReceipts\Pages\CreateStockReceipt;
use App\Filament\Resources\StockReceipts\Pages\EditStockReceipt;
use App\Filament\Resources\StockReceipts\Pages\ViewStockReceipt;
use App\Filament\Resources\StockReceipts\RelationManagers\ReceiptItemsRelationManager;
use App\Filament\Resources\Stocktakes\Pages\ListStocktakes;
use App\Models\Order;
use App\Models\User;
use App\Services\Warehouse\ReceivingService;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * HN-17 / NF-191: the list of the fields of the forms of requests (orders), warehouse, returns and delivery that got a
 * hint. Every field must render one of the named texts, so a removed or swapped hint fails (D-438). Fields of hidden
 * tabs, sections and repeater rows are read from the schema definition.
 */

beforeEach(function (): void {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

/**
 * @param  array<int|string, mixed>  $components
 * @param  array<string, string>  $hints  field name => rendered text
 */
function opsWalk(array $components, string $prefix, array &$hints): void
{
    foreach ($components as $component) {
        if (! $component instanceof Component) {
            continue;
        }

        if ($component instanceof Field) {
            foreach ($component->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents(withHidden: true) ?? [] as $content) {
                if ($content instanceof Text && filled($content->getContent())) {
                    $hints[$prefix.$component->getName()] = (string) $content->getContent();
                }
            }
        }

        if ($component instanceof Repeater) {
            $row = Schema::make($component->getLivewire())->parentComponent($component)->components($component->getDefaultChildComponents());
            opsWalk($row->getComponents(withActions: false, withHidden: true), $prefix.$component->getName().'.', $hints);

            continue;
        }

        foreach ($component->getChildSchemas(withHidden: true) as $key => $schema) {
            if ($key !== Field::BELOW_CONTENT_SCHEMA_KEY) {
                opsWalk($schema->getComponents(withActions: false, withHidden: true), $prefix, $hints);
            }
        }
    }
}

/**
 * @param  Testable<*>  $page
 * @param  string|null  $name  null = the schema of the mounted action
 * @return array<string, string>
 */
function opsHints(Testable $page, ?string $name = 'form'): array
{
    $instance = $page->instance();
    $schema = $instance->getSchema($name ?? (string) $instance->getMountedActionSchemaName());
    expect($schema)->not->toBeNull();

    $hints = [];
    opsWalk($schema->getComponents(withActions: false, withHidden: true), '', $hints);

    return $hints;
}

/**
 * @param  array<string, string>  $rendered
 * @param  array<string, string|list<string>>  $expected  field => hint key, or the keys its state chooses from
 */
function expectOpsHints(array $rendered, array $expected): void
{
    foreach ($expected as $field => $keys) {
        expect($rendered)->toHaveKey($field);
        expect(array_map(fn (string $key): string => __($key), (array) $keys))->toContain($rendered[$field]);
    }
}

it('hints the fields of «Создать заказ» (HN-17)', function (): void {
    manualOrders();
    deliverySettings(['zones_enabled' => true]);

    expectOpsHints(opsHints(Livewire::test(CreateOrder::class)), [
        'customer_id' => 'order_desk.hints.customer',
        'company_id' => 'order_desk.hints.company',
        'group_id' => 'order_desk.hints.group',
        'customer_phone' => 'order_edit.hints.phone',
        'customer_email' => 'order_edit.hints.email',
        'add_product' => 'order_edit.hints.add_product',
        'apply_discounts' => 'order_desk.hints.apply_discounts',
        'promo_code' => 'order_desk.hints.promo_code',
        'manual_discount' => 'order_edit.hints.manual_discount',
        'delivery_method' => 'order_desk.hints.delivery_method',
        'delivery_region' => 'delivery.hints.destination_region',
        'delivery_postal' => 'delivery.hints.destination_postal',
        'delivery_pickup' => 'delivery.hints.destination_pickup',
        'delivery_price' => 'order_desk.manual.hints.delivery_price',
        'address_id' => 'order_desk.hints.saved_address',
        'delivery_address' => 'order_desk.hints.delivery_address',
        'payment_method' => 'order_desk.hints.payment_method',
        'credit_reason' => 'admin_orders.hints.credit_reason',
        'payment_received' => 'order_desk.hints.payment_received',
        'payment_amount' => 'payments.hints.received_amount',
        'desired_date' => 'order_desk.hints.desired_date',
        'source' => 'order_desk.hints.source',
        'notify' => 'order_desk.hints.notify',
        'customer_comment' => 'order_edit.hints.customer_comment',
        'manager_comment' => 'order_edit.hints.manager_comment',
        'consent' => 'order_desk.hints.consent',
        'consent_source' => 'order_desk.hints.consent_source',
        'age_confirmed' => 'order_desk.hints.age_confirmed',
        'review_request' => 'order_desk.hints.review_request',
    ]);
});

it('hints the code of a certificate typed into a manual order (HN-17)', function (): void {
    manualOrders();
    certificatesOn();

    $page = Livewire::test(CreateOrder::class)->mountAction(TestAction::make('addCertificate')->schemaComponent(true, 'form'));

    expectOpsHints(opsHints($page, null), ['code' => 'order_desk.hints.certificate_code']);
});

it('hints the fields of the order editor (HN-17)', function (): void {
    $order = editableOrder([[sellable(), 1, '100.00']]);

    expectOpsHints(opsHints(Livewire::test(EditOrderContents::class, ['record' => $order->uuid])), [
        'add_product' => 'order_edit.hints.add_product',
        'delivery_method' => 'order_edit.hints.delivery_method',
        'delivery_price' => 'order_edit.hints.delivery_price',
        'manual_discount' => 'order_edit.hints.manual_discount',
        'auto_discounts' => 'order_edit.hints.auto_discounts',
        'redeem_certificate' => 'order_edit.hints.redeem_certificate',
        'payment_method' => 'order_edit.hints.payment_method',
        'credit_reason' => 'admin_orders.hints.credit_reason',
        'customer_phone' => 'order_edit.hints.phone',
        'customer_email' => 'order_edit.hints.email',
        'delivery_address' => 'order_edit.hints.delivery_address',
        'customer_comment' => 'order_edit.hints.customer_comment',
        'manager_comment' => 'order_edit.hints.manager_comment',
        'notify' => 'order_edit.hints.notify_no_email',
    ]);
});

it('says who may change the discount to a person without the right (HN-17)', function (): void {
    $order = editableOrder([[sellable(), 1, '100.00']]);
    $this->actingAs(staffWith(['orders.view', 'orders.update', 'orders.edit_items']));

    expectOpsHints(opsHints(Livewire::test(EditOrderContents::class, ['record' => $order->uuid])), [
        'manual_discount' => 'order_edit.hints.manual_discount_forbidden',
    ]);
});

it('says what «Уведомить покупателя» does for an inquiry and with no email (HN-17)', function (): void {
    $edit = fn (Order $order): array => opsHints(Livewire::test(EditOrderContents::class, ['record' => $order->uuid]));
    $order = fn (OrderType $type, ?string $email): Order => editableOrder([[sellable(), 1, '100.00']], $type, [
        'status' => OrderStatus::New, 'customer_email' => $email,
    ]);

    expectOpsHints($edit($order(OrderType::Order, 'buyer@example.com')), ['notify' => 'order_edit.hints.notify_changed']);
    expectOpsHints($edit($order(OrderType::Inquiry, 'buyer@example.com')), ['notify' => 'order_edit.hints.notify_inquiry']);
    expectOpsHints($edit($order(OrderType::Inquiry, null)), ['notify' => 'order_edit.hints.notify']);
    expectOpsHints($edit($order(OrderType::Order, null)), ['notify' => 'order_edit.hints.notify_no_email']);
});

it('hints the actions of the order card (HN-17)', function (): void {
    tracking();
    $desk = desk(['manager_field_enabled' => true]);
    payments();
    creditOn();

    $order = confirmedOrder();
    $card = fn (): Testable => Livewire::test(ViewOrder::class, ['record' => $order->uuid]);

    expectOpsHints(opsHints($card()->mountAction('change_status'), null), [
        'status' => 'admin_orders.hints.status',
        'reserved_until' => 'admin_orders.hints.reserved_until',
        'cancel_shipment' => 'admin_orders.hints.cancel_shipment',
        'tracking_carrier' => 'order_desk.hints.tracking_carrier',
        'tracking_number' => 'order_desk.hints.tracking_number',
        'tracking_url' => 'order_desk.hints.tracking_url',
        'comment' => 'admin_orders.hints.comment',
    ]);
    expectOpsHints(opsHints($card()->mountAction('tracking'), null), [
        'tracking_carrier' => 'order_desk.hints.tracking_carrier',
        'tracking_number' => 'order_desk.hints.tracking_number',
        'tracking_url' => 'order_desk.hints.tracking_url',
        'notify' => 'order_desk.hints.tracking_notify',
    ]);
    expectOpsHints(opsHints($card()->mountAction('manager'), null), ['manager_id' => 'admin_orders.hints.manager']);
    expectOpsHints(opsHints($card()->mountAction('manager_comment'), null), ['manager_comment' => 'order_edit.hints.manager_comment']);
    expect($desk->manager_field_enabled)->toBeTrue();

    $paid = paidOrder('1000.00', ['payment_method' => null]);
    $payCard = fn (): Testable => Livewire::test(ViewOrder::class, ['record' => $paid->uuid]);

    expectOpsHints(opsHints($payCard()->mountAction('add_payment'), null), [
        'amount' => 'payments.hints.amount',
        'paid_at' => 'payments.hints.paid_at',
        'method' => 'payments.hints.method',
        'comment' => 'payments.hints.comment',
        'allow_overpayment' => 'payments.hints.allow_overpayment',
        'notify' => 'payments.hints.notify',
    ]);

    pay($paid, 400, $this->admin);

    expectOpsHints(opsHints($payCard()->mountAction('refund'), null), [
        'amount' => 'payments.hints.refund_amount',
        'paid_at' => 'payments.hints.paid_at',
        'comment' => 'payments.hints.refund_comment',
        'credit_reason' => 'admin_orders.hints.credit_reason',
        'notify' => 'payments.hints.notify',
    ]);
    expectOpsHints(opsHints($payCard()->mountAction('void_payment'), null), [
        'operation' => 'payments.hints.operation',
        'reason' => 'payments.hints.void_reason',
    ]);
});

it('hints the term of a reservation and of a deferred payment (HN-17)', function (): void {
    $reservation = editableOrder([[sellable(), 1, '100.00']], OrderType::Reservation, ['status' => OrderStatus::New]);
    $page = Livewire::test(ViewOrder::class, ['record' => $reservation->uuid])->mountAction('extend');
    expectOpsHints(opsHints($page, null), ['hours' => 'admin_orders.hints.extend_hours']);

    creditOn();
    $customer = makeCustomer();
    creditAccount($customer);
    $order = placeOnCredit($customer, sellable());
    $page = Livewire::test(ViewOrder::class, ['record' => $order->uuid])->mountAction('move_due');
    expectOpsHints(opsHints($page, null), [
        'date' => 'admin_orders.hints.move_due_date',
        'reason' => 'admin_orders.hints.move_due_reason',
    ]);
});

it('hints the fields of a shipment (HN-17)', function (): void {
    shipmentShop();
    $order = courierOrder($this->admin);

    $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->mountAction('create_shipment');

    expectOpsHints(opsHints($page, null), [
        'carrier' => 'shipments.hints.carrier',
        'service' => 'shipments.hints.service',
        'tariff' => 'shipments.hints.tariff',
        'region' => 'shipments.hints.region',
        'postal' => 'shipments.hints.postal',
        'pickup_point' => 'shipments.hints.pickup_point',
        'weight' => ['shipments.hints.weight', 'shipments.hints.weight_unit'],
        'length' => 'shipments.hints.side',
        'declared_value' => 'shipments.hints.declared_value',
        'cod' => 'shipments.hints.cod',
        'comment' => 'shipments.hints.comment',
        'notify' => 'shipments.hints.notify',
    ]);
});

it('hints the fields of a goods receipt (HN-17)', function (): void {
    warehouse(['receiving_enabled' => true]);

    expectOpsHints(opsHints(Livewire::test(CreateStockReceipt::class)), [
        'supplier' => 'receiving.hints.supplier',
        'supplier_doc_number' => 'receiving.hints.supplier_doc_number',
        'update_costs' => 'receiving.hints.update_costs',
        'start_tracking' => 'receiving.hints.start_tracking',
    ]);

    $service = app(ReceivingService::class);
    $receipt = $service->create([], [], $this->admin);
    $lines = Livewire::test(ReceiptItemsRelationManager::class, ['ownerRecord' => $receipt, 'pageClass' => EditStockReceipt::class])
        ->mountTableAction('addLine');
    expectOpsHints(opsHints($lines, null), [
        'unit' => 'receiving.hints.unit',
        'price' => 'receiving.hints.price',
    ]);

    $product = sellable(['stock_qty' => 1]);
    $added = $service->addLines($receipt->id, [['product_id' => $product->id, 'variant_id' => null, 'qty' => 2, 'price' => '10']], $receipt->version, $this->admin);
    $posted = $service->post($receipt->id, $added['receipt']->version, $this->admin);

    $page = Livewire::test(ViewStockReceipt::class, ['record' => $posted->getRouteKey()])->mountAction('cancelReceipt');
    expectOpsHints(opsHints($page, null), ['reason' => 'receiving.hints.cancel_reason']);
});

it('hints the fields of a stock adjustment and of a new stocktake (HN-17)', function (): void {
    warehouse(['journal_enabled' => true, 'stocktaking_enabled' => true]);

    $page = Livewire::test(ListStockMovements::class)->mountAction('adjustStock');
    expectOpsHints(opsHints($page, null), [
        'unit' => 'stock_journal.hints.unit',
        'mode' => 'stock_journal.hints.mode',
        'value' => ['stock_journal.hints.value_change', 'stock_journal.hints.value_set'],
        'reason' => 'stock_journal.hints.reason',
        'comment' => 'stock_journal.hints.comment',
    ]);

    $page = Livewire::test(ListStocktakes::class)->mountAction('start');
    expectOpsHints(opsHints($page, null), [
        'scope' => 'stocktaking.hints.scope',
        'category_ids' => 'stocktaking.hints.categories',
        'uncounted' => 'stocktaking.hints.uncounted',
        'include_open_orders' => 'stocktaking.hints.include_open_orders',
        'hide_book_qty' => 'stocktaking.hints.hide_book_qty',
    ]);
});

it('hints the fields of a return and of its actions (HN-17)', function (): void {
    returnsOn();
    payments();
    $order = soldOrder([[sellable(), 2, '100.00']]);
    pay($order, 200, $this->admin);

    $form = Livewire::withQueryParams(['order' => (string) $order->id])->test(CreateOrderReturn::class);
    expectOpsHints(opsHints($form), [
        'reason' => 'returns.hints.reason',
        'reason_comment' => 'returns.hints.reason_comment',
    ]);

    $draft = draftReturn($order, [0 => 1], user: $this->admin);
    $view = fn (): Testable => Livewire::test(ViewOrderReturn::class, ['record' => $draft->getRouteKey()]);

    expectOpsHints(opsHints($view()->mountAction('post'), null), [
        'mark_refunded' => 'returns.hints.mark_refunded',
        'paid_at' => 'returns.hints.paid_at',
        'method' => 'returns.hints.method',
        'notify' => 'returns.hints.notify',
    ]);

    postReturn($draft, $this->admin);

    expectOpsHints(opsHints($view()->mountAction('markRefunded'), null), [
        'paid_at' => 'returns.hints.paid_at',
        'method' => 'returns.hints.method',
        'notify' => 'returns.hints.notify_money',
    ]);
    expectOpsHints(opsHints($view()->mountAction('cancelReturn'), null), ['reason' => 'returns.hints.cancel_reason']);
});

it('hints the fields of a delivery zone and of the address check (HN-17)', function (): void {
    zonesShop();

    expectOpsHints(opsHints(Livewire::test(CreateDeliveryZone::class)), [
        'sort_order' => 'delivery_zones.hints.sort_order',
        'is_active' => 'delivery_zones.hints.is_active',
        'is_default' => 'delivery_zones.hints.is_default',
        'places.type' => 'delivery_zones.hints.place_type',
        'places.region_code' => 'delivery_zones.hints.region_code',
        'places.value' => ['delivery_zones.hints.city', 'delivery_zones.hints.prefix'],
        'rates.method_code' => 'delivery_zones.hints.method',
        'rates.weight_to' => 'delivery_zones.hints.weight_to',
        'rates.price' => 'delivery_zones.hints.price',
        'rates.days_min' => 'delivery_zones.hints.days',
        'rates.days_max' => 'delivery_zones.hints.days_max',
        'rates.extra_per_kg' => 'delivery_zones.hints.extra_per_kg',
    ]);

    $page = Livewire::test(ListDeliveryZones::class)->mountAction('checkAddress');
    expectOpsHints(opsHints($page, null), ['weight' => 'delivery_zones.hints.check_weight']);
});

it('says the units under the shared weight and dimension inputs (HN-17)', function (): void {
    deliverySettings(['dimensions_enabled' => true]);

    expectOpsHints(opsHints(Livewire::test(CreateCategory::class)), [
        'default_weight_g' => 'delivery.hints.weight_unit',
        'default_length_mm' => 'delivery.hints.side_unit',
    ]);
});
