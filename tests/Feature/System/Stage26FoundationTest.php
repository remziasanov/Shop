<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Enums\AdminTable;
use App\Enums\AuditAction;
use App\Enums\CheckStatus;
use App\Enums\ConsentSource;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Enums\ReportDimension;
use App\Enums\ReportSaleMode;
use App\Enums\SalesMode;
use App\Enums\StaffOrderAction;
use App\Events\OrderChangedForReports;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Widgets\RequestsByChannelWidget;
use App\Models\AdminAuditEntry;
use App\Models\AdminTableView;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReportDailyProduct;
use App\Models\ReportDailySale;
use App\Models\ReportDay;
use App\Models\Role;
use App\Models\User;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderChannelResolver;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\System\CheckResult;
use App\Services\System\EnvironmentChecker;
use App\Services\Telegram\Staff\StaffOrderActions;
use App\Services\Users\PermissionRegistry;
use App\Services\Variants\OrderItemSnapshot;
use App\Settings\OrderDeskSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/**
 * Stage 26 «Отчёты продаж и работа менеджера» foundation (TZ section 37): settings, rights, tables, models, the cost
 * snapshot (RP-05) and the responsible manager (RP-12).
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** The page as it is once a tab is live: the rights and the save are testable before that. */
class LiveOrderDeskSettings extends ManageOrderDeskSettings
{
    public static function hasLiveTab(): bool
    {
        return true;
    }
}

function stage26Check(string $key): CheckResult
{
    return collect(app(EnvironmentChecker::class)->run())->firstWhere('key', $key);
}

function deskSettings(array $values): OrderDeskSettings
{
    $settings = app(OrderDeskSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

// ------------------------------------------------------------------ settings (NF-81)

it('has all five features and the manager interface off after an update, with the other defaults of section 37 (NF-81, RP-01, DO-01, PS-01, TR-01, RP-18)', function (): void {
    $settings = app(OrderDeskSettings::class);

    expect([$settings->reports_enabled, $settings->manual_order_enabled, $settings->payments_enabled, $settings->tracking_enabled, $settings->saved_views_enabled])
        ->toBe([false, false, false, false, false])
        ->and($settings->manager_field_enabled)->toBeFalse()
        ->and($settings->report_sale_mode)->toBe(ReportSaleMode::Placed)
        ->and($settings->reports_dashboard)->toBeTrue()
        ->and($settings->reports_timezone)->toBeNull()
        ->and($settings->manual_order_sources)->toBe(['Телефон', 'Мессенджер', 'В магазине', 'Другое'])
        ->and($settings->manual_consent_text)->toBeNull()
        ->and($settings->manual_order_status)->toBe(OrderStatus::New)
        ->and($settings->manual_notify_customer)->toBeTrue()
        ->and($settings->manual_notify_shop)->toBeFalse()
        ->and([$settings->payment_notify_paid, $settings->payment_notify_partial, $settings->payment_notify_refund, $settings->payment_show_to_customer, $settings->payment_telegram_button])
        ->toBe([false, false, false, false, false])
        ->and($settings->tracking_required)->toBeFalse()
        ->and($settings->tracking_notify_shipped)->toBeTrue()
        ->and(array_column($settings->shipping_carriers, 'code'))->toBe(['cdek', 'pochta', 'boxberry', 'yandex', 'other'])
        ->and(array_column($settings->shipping_carriers, 'active'))->toBe([true, true, true, true, true])
        ->and($settings->shipping_carriers[0]['url_template'])->toBe('https://www.cdek.ru/ru/tracking?order_id={track}')
        ->and($settings->shipping_carriers[3]['url_template'])->toBeNull()
        ->and($settings->saved_views_hidden_presets)->toBe([]);
});

it('opens the settings page only with its rights (NF-82)', function (): void {
    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.update']));
    expect(LiveOrderDeskSettings::canAccess())->toBeFalse();
    $this->get(ManageOrderDeskSettings::getUrl())->assertForbidden();

    $this->actingAs(staffWith(['dashboard.view', 'settings.order_desk.view']));
    expect(LiveOrderDeskSettings::canAccess())->toBeTrue()
        ->and(Livewire::test(LiveOrderDeskSettings::class)->instance()->canEdit())->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'settings.order_desk.update']));
    expect(Livewire::test(LiveOrderDeskSettings::class)->instance()->canEdit())->toBeTrue();
});

it('is closed by its address and out of the menu while no tab is live (NF-81)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $live = array_filter(ManageOrderDeskSettings::TABS, fn (string $tab): bool => $tab::isLive()) !== [];
    $response = $this->get(ManageOrderDeskSettings::getUrl());

    expect(ManageOrderDeskSettings::canAccess())->toBe($live)
        ->and(ManageOrderDeskSettings::shouldRegisterNavigation())->toBe($live);
    $live ? $response->assertOk()->assertSee('Заказы и отчёты') : $response->assertForbidden();
});

it('shows only live tabs and keeps stored values on save (NF-81)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $page = Livewire::test(LiveOrderDeskSettings::class);
    $fields = ['reports_enabled', 'manual_order_enabled', 'payments_enabled', 'tracking_enabled', 'manager_field_enabled', 'saved_views_enabled'];
    expect(ManageOrderDeskSettings::TABS)->toHaveCount(count($fields));

    foreach (ManageOrderDeskSettings::TABS as $index => $tab) {
        $tab::isLive() ? $page->assertFormFieldIsVisible($fields[$index]) : $page->assertFormFieldIsHidden($fields[$index]);
    }

    $page->call('save')->assertHasNoFormErrors();

    app()->forgetInstance(OrderDeskSettings::class);
    expect(app(OrderDeskSettings::class)->manual_order_sources)->toHaveCount(4)
        ->and(app(OrderDeskSettings::class)->shipping_carriers)->toHaveCount(5)
        ->and(app(OrderDeskSettings::class)->report_sale_mode)->toBe(ReportSaleMode::Placed)
        ->and(app(OrderDeskSettings::class)->manager_field_enabled)->toBeFalse()
        // NF-81: the change is journaled without any values.
        ->and(AdminAuditEntry::query()->where('action', AuditAction::OrderDeskSettingsChanged->value)->firstOrFail()->data)->toBeNull();
});

it('converts form values to the types of the settings: enums, nulls and lists (NF-81)', function (): void {
    $page = new ManageOrderDeskSettings;
    $mutate = Closure::bind(fn (array $data): array => $this->mutateFormDataBeforeSave($data), $page, ManageOrderDeskSettings::class);

    $data = $mutate([
        'report_sale_mode' => 'completed',
        'manager_field_enabled' => true,
        'manual_order_status' => 'confirmed',
        'manual_consent_text' => '   ',
        'manual_order_sources' => [' Телефон ', '', 'Телефон', 'Сайт'],
        'shipping_carriers' => ['uuid-1' => ['code' => 'x', 'name' => ' X ', 'url_template' => '', 'active' => 1]],
    ]);

    expect($data['report_sale_mode'])->toBe(ReportSaleMode::Completed)
        ->and($data['manual_order_status'])->toBe(OrderStatus::Confirmed)
        ->and($data['manual_consent_text'])->toBeNull()
        ->and($data['manager_field_enabled'])->toBeTrue()
        ->and($data['manual_order_sources'])->toBe(['Телефон', 'Сайт'])
        ->and($data['shipping_carriers'])->toBe([['code' => 'x', 'name' => 'X', 'url_template' => null, 'active' => true]]);

    deskSettings($data);
    app()->forgetInstance(OrderDeskSettings::class);
    expect(app(OrderDeskSettings::class)->report_sale_mode)->toBe(ReportSaleMode::Completed)
        ->and(app(OrderDeskSettings::class)->manual_order_status)->toBe(OrderStatus::Confirmed)
        ->and(app(OrderDeskSettings::class)->manager_field_enabled)->toBeTrue()
        ->and(app(OrderDeskSettings::class)->manual_consent_text)->toBeNull();
});

// ------------------------------------------------------------------ rights (NF-82)

it('adds the rights of section 37 and gives «Менеджер» only orders.create and orders.payment (NF-82)', function (): void {
    $all = ['orders.create', 'orders.payment', 'reports.view', 'reports.margin', 'reports.export', 'table_views.manage',
        'settings.order_desk.view', 'settings.order_desk.update'];
    $granted = ['orders.create', 'orders.payment'];
    $manager = Role::query()->where('code', 'manager')->firstOrFail();

    expect(PermissionRegistry::all())->toContain(...$all)
        ->and(PermissionRegistry::managerDefaults())->toContain(...$granted)
        ->and($manager->storedPermissions())->toContain(...$granted)
        ->and(array_intersect($manager->storedPermissions(), array_diff($all, $granted)))->toBe([])
        ->and(PermissionRegistry::isSensitive('settings.order_desk.view'))->toBeTrue()
        ->and(PermissionRegistry::label('orders.create'))->toBe('Обращения: создание заказа вручную')
        ->and(PermissionRegistry::label('reports.margin'))->toBe('Отчёты: маржа и себестоимость')
        ->and(PermissionRegistry::label('table_views.manage'))->toBe('Представления таблиц: общие представления')
        ->and(PermissionRegistry::label('settings.order_desk.update'))->toBe('Настройки: заказы и отчёты: изменение');
});

it('grants only the missing rows to the system role and keeps a customised role (NF-82)', function (): void {
    $migration = require database_path('migrations/2026_12_23_100001_grant_manager_order_desk_permissions.php');
    $manager = Role::query()->where('code', 'manager')->firstOrFail();
    DB::table('role_permissions')->where('role_id', $manager->id)->where('permission', 'orders.update')->delete();
    DB::table('role_permissions')->where('role_id', $manager->id)->where('permission', 'orders.create')->delete();
    $before = (int) DB::table('roles')->where('id', $manager->id)->value('permissions_version');

    $migration->up();
    $migration->up();

    expect($manager->fresh()->storedPermissions())->toContain('orders.create', 'orders.payment')
        ->not->toContain('orders.update')
        ->and((int) DB::table('roles')->where('id', $manager->id)->value('permissions_version'))->toBe($before + 1);
});

// ------------------------------------------------------------------ tables and models (NF-86)

it('has the tables, columns and indexes of section 37 (NF-86)', function (string $table, array $columns): void {
    expect(Schema::hasColumns($table, $columns))->toBeTrue();
})->with([
    ['orders', ['manager_id', 'created_by_user_id', 'manual_source', 'consent_source', 'payment_status', 'paid_amount', 'paid_at',
        'shipping_carrier', 'shipping_carrier_name', 'tracking_number', 'tracking_url']],
    ['order_items', ['cost_price']],
    ['order_payments', ['order_id', 'kind', 'amount', 'method', 'paid_at', 'comment', 'user_id', 'source', 'voided_at', 'voided_by_user_id', 'created_at']],
    ['report_days', ['day', 'dirty_at', 'computed_at']],
    ['report_daily_sales', ['day', 'dimension', 'dim_key', 'dim_hash', 'label', 'orders_count', 'items_qty', 'goods_total', 'discount_total', 'delivery_total', 'revenue', 'costed_goods_total', 'cost_total']],
    ['report_daily_products', ['day', 'product_id', 'variant_id', 'category_id', 'orders_count', 'qty', 'goods_total', 'costed_qty', 'costed_goods_total', 'cost_total']],
    ['admin_table_views', ['table_key', 'user_id', 'name', 'state', 'position', 'created_at', 'updated_at']],
]);

it('indexes the columns the reports and lists filter on (NF-86)', function (): void {
    $indexes = array_column(Schema::getIndexes('orders'), 'name');

    expect($indexes)->toContain('orders_created_at_index', 'orders_payment_status_created_at_index', 'orders_manager_id_created_at_index', 'orders_tracking_number_index')
        ->and(Schema::getForeignKeys('report_daily_products'))->toBe([])
        ->and(Schema::getForeignKeys('report_daily_sales'))->toBe([]);
});

it('rolls the stage 26 migrations back and applies them again (NF-86)', function (): void {
    $migrations = array_map(
        fn (string $name): object => require database_path('migrations/'.$name.'.php'),
        ['2026_12_23_100001_grant_manager_order_desk_permissions', '2026_12_23_100002_add_order_desk_columns_to_orders',
            '2026_12_23_100003_add_cost_price_to_order_items', '2026_12_23_100004_create_order_payments_table',
            '2026_12_23_100005_create_report_tables', '2026_12_23_100006_create_admin_table_views_table'],
    );

    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    expect(Schema::hasColumn('orders', 'payment_status'))->toBeFalse()
        ->and(Schema::hasColumn('orders', 'manager_id'))->toBeFalse()
        ->and(Schema::hasColumn('order_items', 'cost_price'))->toBeFalse()
        ->and(Schema::hasTable('order_payments'))->toBeFalse()
        ->and(Schema::hasTable('report_daily_sales'))->toBeFalse()
        ->and(Schema::hasTable('admin_table_views'))->toBeFalse();

    foreach ($migrations as $migration) {
        $migration->up();
    }

    expect(Schema::hasColumns('orders', ['payment_status', 'manager_id', 'tracking_url']))->toBeTrue()
        ->and(Schema::hasTable('report_days'))->toBeTrue();
})->skip(fn (): bool => Schema::getConnection()->getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL; checked there by migrate:rollback.');

it('gives existing and new requests the defaults and keeps the new fields out of mass assignment (NF-86, PS-02, DO-07)', function (): void {
    $order = Order::factory()->create();

    expect($order->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($order->consent_source)->toBe(ConsentSource::Form)
        ->and($order->refresh()->paid_amount)->toBe('0.00')
        ->and($order->manager_id)->toBeNull();

    foreach (['manager_id', 'created_by_user_id', 'manual_source', 'consent_source', 'payment_status', 'paid_amount', 'paid_at', 'shipping_carrier', 'shipping_carrier_name', 'tracking_number', 'tracking_url'] as $column) {
        expect((new Order)->isFillable($column))->toBeFalse();
    }
});

it('stores the payment journal and removes it with its request (PS-02)', function (): void {
    $user = User::factory()->create();
    $payment = OrderPayment::factory()->create(['user_id' => $user->id, 'method' => 'Перевод']);
    OrderPayment::factory()->refund()->voided()->create(['order_id' => $payment->order_id]);
    $order = $payment->order;

    expect($order->payments)->toHaveCount(2)
        ->and($order->payments[1]->kind)->toBe(PaymentKind::Refund)
        ->and($order->payments[1]->voided_at)->not->toBeNull()
        ->and($payment->refresh()->amount)->toBe('1000.00')
        ->and($payment->user?->id)->toBe($user->id);

    $order->forceDelete();
    expect(OrderPayment::query()->count())->toBe(0);
});

it('keeps the aggregate rows unique per day (RP-06)', function (): void {
    $day = ReportDay::factory()->dirty()->create(['day' => '2026-12-01']);
    $sale = ReportDailySale::factory()->create(['day' => '2026-12-01', 'dimension' => ReportDimension::Channel, 'dim_key' => str_repeat('я', 320)]);
    ReportDailyProduct::factory()->create(['day' => '2026-12-01', 'product_id' => 5]);

    expect($day->refresh()->day)->toBe('2026-12-01')
        ->and($day->dirty_at)->not->toBeNull()
        ->and($sale->refresh()->dim_hash)->toBe(sha1(str_repeat('я', 320)))
        ->and(mb_strlen($sale->dim_key))->toBe(320)
        ->and(ReportDailySale::query()->where('day', '2026-12-01')->count())->toBe(1)
        ->and(fn () => ReportDay::factory()->create(['day' => '2026-12-01']))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => ReportDailySale::factory()->create(['day' => '2026-12-01', 'dimension' => ReportDimension::Channel, 'dim_key' => str_repeat('я', 320)]))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => ReportDailyProduct::factory()->create(['day' => '2026-12-01', 'product_id' => 5]))->toThrow(UniqueConstraintViolationException::class);
});

it('stores a saved view and drops the personal ones with their owner (RP-21)', function (): void {
    $user = User::factory()->create();
    $personal = AdminTableView::factory()->create(['user_id' => $user->id, 'table_key' => AdminTable::Products, 'state' => ['tab' => 'all']]);
    AdminTableView::factory()->shared()->create();

    expect($personal->refresh()->table_key)->toBe(AdminTable::Products)
        ->and($personal->state)->toBe(['tab' => 'all'])
        ->and($personal->user?->id)->toBe($user->id);

    $user->delete();
    expect(AdminTableView::query()->count())->toBe(1)
        ->and(AdminTableView::query()->firstOrFail()->user_id)->toBeNull();
});

// ------------------------------------------------------------------ channel «Вручную» (DO-03)

it('labels the manual channel and offers it only while manual orders are on (DO-03, NF-81)', function (): void {
    expect(OrderChannel::Manual->label())->toBe('Вручную')
        ->and(OrderChannel::Manual->color())->toBe('warning')
        ->and(OrderChannel::options())->toHaveKey('manual')
        ->and(OrderChannel::options(false))->not->toHaveKey('manual');

    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(RequestsByChannelWidget::class)->assertDontSee('Вручную');

    deskSettings(['manual_order_enabled' => true]);
    Livewire::test(RequestsByChannelWidget::class)->assertSee('Вручную');
});

it('offers «Вручную» in the channel filter of the list only while manual orders are on (DO-03, NF-81)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $offered = fn (): bool => array_key_exists('manual', Livewire::test(ListOrders::class)->instance()->getTable()->getFilter('channel')->getOptions());

    expect($offered())->toBeFalse();

    deskSettings(['manual_order_enabled' => true]);
    expect($offered())->toBeTrue();
});

it('shows existing manual orders in the widget after the feature is switched off (DO-03)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    Order::factory()->channel(OrderChannel::Manual)->create(['total' => '500.00']);

    Livewire::test(RequestsByChannelWidget::class)->assertSee('Вручную');
});

it('survives a dashboard cache written without the manual channel (NF-86)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    deskSettings(['manual_order_enabled' => true]);
    Cache::put('dashboard:channels', array_fill_keys(['web', 'pwa', 'telegram'], ['count' => 0, 'sum' => 0]), 60);

    Livewire::test(RequestsByChannelWidget::class)->assertOk()->assertSee('Вручную');
});

it('never takes the manual channel from a storefront request (DO-03)', function (): void {
    expect(app(OrderChannelResolver::class)->resolve('manual'))->toBe(OrderChannel::Web);
});

// ------------------------------------------------------------------ cost snapshot (RP-05)

it('snapshots the purchase price at checkout, reservation and inquiry, also while reports are off (RP-05)', function (): void {
    $product = sellable(['cost_price' => '600.00']);
    $inquired = sellable(['cost_price' => '12.50', 'sales_mode' => SalesMode::Inquiry]);
    $unknown = sellable(['cost_price' => null]);
    $orders = app(OrderService::class);

    $checkout = $orders->createFromCart(cartWith($product, $unknown), checkoutData());
    $reservation = $orders->createReservation($product, reservationData());
    $inquiry = $orders->createInquiry($inquired, inquiryData());

    expect($checkout->items()->pluck('cost_price', 'product_id')->all())->toBe([$product->id => '600.00', $unknown->id => null])
        ->and($reservation->items->first()->cost_price)->toBe('600.00')
        ->and($inquiry->items->first()->cost_price)->toBe('12.50')
        ->and($checkout->items->first()->toArray())->not->toHaveKey('cost_price');
});

it('takes the cost of the variant, else of the card (RP-05)', function (): void {
    $product = sellable(['has_variants' => true, 'cost_price' => '100.00']);
    $own = ProductVariant::factory()->create(['product_id' => $product->id, 'cost_price' => '70.00', 'stock_qty' => 5]);
    $inherits = ProductVariant::factory()->create(['product_id' => $product->id, 'cost_price' => null, 'stock_qty' => 5]);
    $snapshots = app(OrderItemSnapshot::class);

    expect($snapshots->for($product, $own)['cost_price'])->toBe('70.00')
        ->and($snapshots->for($product, $inherits)['cost_price'])->toBe('100.00');
});

it('snapshots the cost of a variant sold through the checkout (RP-05)', function (): void {
    $product = sellable(['has_variants' => true, 'cost_price' => '100.00']);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'cost_price' => '70.00', 'stock_qty' => 5]);
    $cart = Cart::factory()->create();
    CartItem::factory()->forVariant($variant)->create(['cart_id' => $cart->id]);

    $order = app(OrderService::class)->createFromCart($cart, checkoutData());

    expect($order->items->first()->variant_id)->toBe($variant->id)
        ->and($order->items->first()->cost_price)->toBe('70.00');
});

it('snapshots the cost of a position added in the editor and keeps the one already stored (RP-05)', function (): void {
    $first = sellable(['cost_price' => '600.00']);
    $second = sellable(['cost_price' => '55.00']);
    $order = editableOrder([[$first, 1]]);
    $order->items->first()->forceFill(['cost_price' => '600.00'])->save();
    Product::query()->whereKey($first->id)->update(['cost_price' => '999.00']);

    saveEdit($order, addItem(withQty($order, $first, 2), $second, 1));

    expect($order->items()->pluck('cost_price', 'product_id')->all())->toBe([$first->id => '600.00', $second->id => '55.00']);
});

it('snapshots the cost of an order made from an inquiry (RP-05)', function (): void {
    $product = sellable(['cost_price' => '321.00']);
    $inquiry = app(OrderService::class)->createInquiry(sellable(['sales_mode' => SalesMode::Inquiry]), inquiryData());
    $data = new EditData([new EditItem(null, $product->id, null, 1, null)], 'Иван', '+79001234567', null, null, null, 0, 0);

    $order = app(OrderService::class)->createFromInquiry($inquiry, (int) $inquiry->version, $data, editAdmin());

    expect($order->items->first()->cost_price)->toBe('321.00');
});

// ------------------------------------------------------------------ responsible manager (RP-12)

it('makes the first staff member who changes the status responsible and keeps them (RP-12)', function (): void {
    $order = editableOrder([[sellable(), 1]]);
    $first = editAdmin();
    $second = editAdmin();
    $service = app(OrderService::class);

    $service->changeStatus($order, OrderStatus::Confirmed, $first);
    $service->changeStatus($order, OrderStatus::Ready, $second);

    expect($order->refresh()->manager_id)->toBe($first->id)
        ->and($order->manager?->id)->toBe($first->id);
});

it('assigns nobody for a system change (RP-12)', function (): void {
    $order = editableOrder([[sellable(), 1]]);

    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed);

    expect($order->refresh()->manager_id)->toBeNull();
});

it('assigns the manager on extending a reservation and tells the reports (RP-12)', function (): void {
    $reservation = editableOrder([[sellable(), 1]], OrderType::Reservation, ['reserved_until' => now()->addDay()]);
    $staff = editAdmin();
    Event::fake([OrderChangedForReports::class]);

    app(OrderService::class)->extendReservation($reservation, 24, $staff);
    app(OrderService::class)->extendReservation($reservation, 24, editAdmin());

    expect($reservation->refresh()->manager_id)->toBe($staff->id);
    Event::assertDispatchedTimes(OrderChangedForReports::class, 1);
});

it('assigns the manager on saving a changed order, not on an unchanged one or a comment (RP-12)', function (): void {
    $product = sellable();
    $order = editableOrder([[$product, 1]]);
    $staff = editAdmin();

    saveEdit($order, editData($order), editAdmin());
    app(OrderEditor::class)->saveManagerComment($order->id, 'позвонить', editAdmin());
    expect($order->refresh()->manager_id)->toBeNull();

    saveEdit($order, withQty($order, $product, 2), $staff);
    saveEdit($order, withQty($order, $product, 3), editAdmin());

    expect($order->refresh()->manager_id)->toBe($staff->id);
});

it('assigns the creator of an order made from an inquiry and announces it (RP-12, RP-07)', function (): void {
    $product = sellable();
    $inquiry = app(OrderService::class)->createInquiry(sellable(['sales_mode' => SalesMode::Inquiry]), inquiryData());
    $staff = editAdmin();
    $data = new EditData([new EditItem(null, $product->id, null, 1, null)], 'Иван', '+79001234567', null, null, null, 0, 0);
    Event::fake([OrderChangedForReports::class]);

    $order = app(OrderService::class)->createFromInquiry($inquiry, (int) $inquiry->version, $data, $staff);

    expect($order->manager_id)->toBe($staff->id)
        ->and($inquiry->refresh()->manager_id)->toBe($staff->id);
    Event::assertDispatched(OrderChangedForReports::class, fn (OrderChangedForReports $event): bool => $event->order->id === $order->id);
});

it('counts a Telegram staff button too (RP-12)', function (): void {
    $order = editableOrder([[sellable(), 1]]);
    $staff = editAdmin();

    app(StaffOrderActions::class)->perform($staff, $order->id, StaffOrderAction::Confirm, $order->version, 'chat');

    expect($order->refresh()->manager_id)->toBe($staff->id);
});

it('counts the Telegram «Продлить» button too (RP-12)', function (): void {
    $reservation = editableOrder([[sellable(), 1]], OrderType::Reservation, ['reserved_until' => now()->addDay()]);
    $staff = editAdmin();

    app(StaffOrderActions::class)->perform($staff, $reservation->id, StaffOrderAction::Extend, $reservation->version, 'chat');

    expect($reservation->refresh()->manager_id)->toBe($staff->id);
});

it('announces deletion and restoring of a request (RP-07)', function (): void {
    $order = Order::factory()->create();
    Event::fake([OrderChangedForReports::class]);

    app(OrderService::class)->delete($order, editAdmin());
    Order::withTrashed()->findOrFail($order->id)->restore();

    Event::assertDispatchedTimes(OrderChangedForReports::class, 2);
});

// ------------------------------------------------------------------ shop:doctor (NF-86)

it('reports the features, the days to recalculate and the time zone (NF-86, RP-03)', function (): void {
    expect(stage26Check('order_desk')->value)->toBe('выключен')
        ->and(stage26Check('report_days')->value)->toBe('выключен');

    deskSettings(['reports_enabled' => true, 'payments_enabled' => true, 'manager_field_enabled' => true, 'reports_timezone' => 'Asia/Tomsk']);
    ReportDay::factory()->dirty()->create();

    expect(stage26Check('order_desk')->value)->toBe('отчёты продаж, отметка оплаты, ответственный менеджер')
        ->and(stage26Check('report_days')->value)->toStartWith('1, последний:')
        ->and(stage26Check('report_timezone')->status)->toBe(CheckStatus::Warning);

    deskSettings(['reports_timezone' => config('app.timezone')]);
    expect(stage26Check('report_timezone')->status)->toBe(CheckStatus::Ok);
});
