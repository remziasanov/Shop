<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\SystemRole;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\NewRequestShopMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Pricing\PriceResolver;
use App\Services\Stock\StockService;
use App\Services\Telegram\Staff\StaffOrderNotifier;
use App\Settings\B2bSettings;
use App\Settings\IntegrationSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/admin_outline.php';

/**
 * NF-173: «after the update nothing changed». The outline (text, fields, buttons, links — {@see outlineOf()}) and the
 * number of SQL queries of the key pages and actions, the prices of a few products, groups and quantities, the answers
 * of the stage 36 API paths and the messages about a new request. The
 * fixtures in tests/Fixtures/stage36-baseline were made by this very function on origin/main before stage 36, so it may
 * only use code that existed there.
 *
 * They prove «as on main» only until the next intended change of these pages; after such a change regenerate them on the
 * code to compare with (a temporary `git worktree` of that ref, this file and the test copied there, then
 * `UPDATE_SNAPSHOTS=1 php artisan test tests/Feature/Integrations/NothingChangedTest.php`) or drop the test.
 *
 * Run it on a fresh database: it sets the ids it needs.
 *
 * @return array<string, string> name => outline or figures
 */
function stage36Snapshot(object $test): array
{
    $test->travelTo('2027-03-01 12:00:00');
    fake()->seed(36);

    $category = Category::factory()->create(['id' => 3601, 'name' => 'Обувь', 'slug' => 'obuv', 'description' => null]);
    $product = Product::factory()->inCategory($category)->create([
        'id' => 3611, 'name' => 'Ботинки', 'slug' => 'botinki', 'sku' => 'BASE-1', 'brand' => null, 'short_description' => 'Описание',
        'description' => null, 'base_price' => '500.00', 'stock_qty' => 50, 'created_at' => Carbon::parse('2026-01-01'),
    ]);
    $second = Product::factory()->inCategory($category)->create([
        'id' => 3612, 'name' => 'Кеды', 'slug' => 'kedy', 'sku' => 'BASE-2', 'brand' => null, 'short_description' => null,
        'description' => null, 'base_price' => '300.00', 'stock_qty' => 7, 'created_at' => Carbon::parse('2026-01-02'),
    ]);

    $wholesale = CustomerGroup::factory()->create(['id' => 3621, 'code' => 'group-quui18', 'name' => 'Опт', 'default_discount_percent' => '10.00']);
    gpTier($product, $wholesale, 1, '450.00');
    gpTier($product, $wholesale, 10, '400.00');

    $figures = [];
    $groups = ['retail' => CustomerGroup::retail(), 'wholesale' => $wholesale];

    foreach ($groups as $code => $group) {
        foreach (['BASE-1' => $product, 'BASE-2' => $second] as $sku => $item) {
            foreach ([1, 9, 10, 100] as $qty) {
                $price = app(PriceResolver::class)->resolve($item->fresh(), $group, $qty);
                $figures[] = "{$code} {$sku} x{$qty}: {$price->unitPrice} {$price->source->value}";
            }
        }
    }

    $outlines = ['prices' => implode("\n", $figures)."\n"];
    $queries = [];

    $page = function (string $name, string $url, string $element = 'body') use ($test, &$outlines, &$queries): void {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $test->get($url);
        expect($response->getStatusCode())->toBe(200, $url);
        $queries[] = $name.': '.count(DB::getQueryLog());
        DB::disableQueryLog();
        $outlines[$name] = outlineOf((string) $response->getContent(), $element);
    };

    // ---- the storefront: a guest with a cart, then a signed-in customer with a company and an order
    $cart = cartWith($product, $second);
    $cart->forceFill(['token' => '00000000-0000-4000-8000-000000000036'])->save();
    $test->withCookie('cart', $cart->token);

    $page('shop-home', '/');
    $page('shop-category', '/catalog/obuv');
    $page('shop-product', '/product/botinki');
    $page('shop-cart', '/cart');
    $page('shop-checkout', '/checkout');
    $page('shop-login', '/account/login');

    $customer = Customer::factory()->create(['id' => 3631, 'uuid' => '00000000-0000-4000-8000-000000003631', 'name' => 'Покупатель Снимка', 'email' => 'buyer@example.test', 'phone' => null]);
    CustomerCompany::factory()->create(['id' => 3641, 'customer_id' => $customer->id, 'name' => 'ООО «Снимок»']);
    $order = Order::factory()->create([
        'id' => 3651, 'uuid' => '00000000-0000-4000-8000-000000003651', 'number' => 'Z-03651', 'customer_name' => 'Покупатель Снимка',
        'customer_phone' => '+79000000036', 'items_total' => '500.00', 'total' => '500.00',
    ]);
    $order->forceFill(['customer_id' => $customer->id])->save();
    OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'sku' => 'BASE-1', 'name' => 'Ботинки', 'unit' => 'шт', 'price' => '500.00', 'qty' => 1, 'total' => '500.00']);

    signInCustomer($test, $customer->refresh());
    $page('shop-account', '/account');
    // CO-03: the page asks whether companies are on; the settings are warm on a running shop, as for the menu below.
    if (class_exists(B2bSettings::class)) {
        app(B2bSettings::class)->toArray();
    }
    $page('shop-account-company', '/account/company');
    $page('shop-account-orders', '/account/orders');
    Auth::guard('customer')->logout();
    $test->flushSession();

    // ---- actions: the query counts of placing an order, changing its status and writing a stock figure
    $count = function (string $name, Closure $action) use (&$queries): void {
        Cache::flush();
        // WH-01: a switched off function is checked through the cached settings, which are warm on a running shop; the
        // class does not exist on main.
        if (class_exists(IntegrationSettings::class)) {
            app(IntegrationSettings::class)->toArray();
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();
        $queries[] = $name.': '.count(DB::getQueryLog());
        DB::disableQueryLog();
    };

    $role = fn (SystemRole $code): int => (int) Role::query()->where('code', $code->value)->value('id');
    $admin = User::factory()->create(['id' => 3661, 'name' => 'Outline Admin', 'email' => 'admin@example.test', 'role_id' => $role(SystemRole::Admin)]);

    resetFormGuard();
    $count('action-checkout', fn () => fillCheckout(livewireWithCart(CheckoutForm::class, $cart))->call('submit')->assertHasNoErrors());
    $count('action-status', fn () => app(OrderService::class)->changeStatus($order->refresh(), OrderStatus::Confirmed, $admin));
    $count('action-stock', fn () => app(StockService::class)->setStock($second->refresh(), 20));

    // ---- the admin panel
    $test->actingAs($admin);
    // CP-01: the menu checks the switch of contract prices in the settings, warm on a running shop like the ones above;
    // the class does not exist on main.
    if (class_exists(B2bSettings::class)) {
        app(B2bSettings::class)->toArray();
    }
    $page('admin-users', '/admin/users', 'aside');
    $outlines['admin-menu'] = implode("\n", array_values(array_filter(explode("\n", $outlines['admin-users']), fn (string $line): bool => str_starts_with($line, 'a '))))."\n";
    unset($outlines['admin-users']);

    foreach ([
        'admin-orders' => '/admin/orders',
        'admin-order' => '/admin/orders/'.$order->getRouteKey(),
        'admin-customers' => '/admin/customers',
        'admin-customer' => '/admin/customers/'.$customer->getRouteKey(),
        'admin-products' => '/admin/products',
        'admin-customer-groups' => '/admin/customer-groups',
        'admin-price-history' => '/admin/price-history',
        'admin-imports' => '/admin/imports',
        'admin-exports' => '/admin/exports',
    ] as $name => $url) {
        $page($name, $url, 'main');
    }

    // Last, so that they cannot warm anything the query counts above depend on.
    // ---- the messages about a new request: the letter to the customer, the letter and the Telegram message to the staff
    $letter = function (Mailable $mail): string {
        $subject = $mail->envelope()->subject;

        // The footer of the mail theme prints the year of the machine, not of the test clock.
        return 'Subject: '.$subject."\n".preg_replace('/© \d{4}/u', '© YYYY', outlineOf($mail->render(), 'body'));
    };
    $outlines['mail-customer-placed'] = $letter(new OrderPlacedCustomerMail($order->fresh()->forceFill(['customer_email' => 'buyer@example.test'])));
    $outlines['mail-staff-new'] = $letter(new NewRequestShopMail($order->fresh()));
    $telegram = app(StaffOrderNotifier::class)->content($order->fresh());
    $outlines['telegram-staff-new'] = preg_replace('#https?:\\\\?/\\\\?/[^/"\\s\\\\]+#', '', $telegram['text']."\n".json_encode($telegram['markup'], JSON_UNESCAPED_UNICODE))."\n";

    // ---- the API paths of stage 36: while everything is off they answer like any unknown address. Debug off, as on a
    // live shop (and the trace would hold the paths of the machine).
    $debug = config('app.debug');
    config(['app.debug' => false]);
    $answer = function (string $method, string $path) use ($test): string {
        $response = $test->json($method, $path);

        $plain = ltrim($path, '/');

        return $response->getStatusCode().' '.str_replace([$plain, str_replace('/', '\\/', $plain)], '{path}', (string) $response->getContent());
    };
    $api = [];

    foreach (['GET' => '/api/v1/orders', 'POST' => '/api/v1/stock'] as $method => $path) {
        $actual = $answer($method, $path);
        expect($actual)->toBe($answer($method, '/api/v1/no-such-route'), $method.' '.$path);
        $api[] = "{$method} {$path}: {$actual}";
    }

    $outlines['api'] = implode("\n", $api)."\n";
    config(['app.debug' => $debug]);

    // The menu is compared on its own: its query count belongs to the users page.
    $outlines['queries'] = implode("\n", $queries)."\n";

    return $outlines;
}
