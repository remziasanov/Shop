<?php

declare(strict_types=1);

/**
 * Child process of ParallelStockMysqlTest: one stock or variant operation in its own PHP process and its own database
 * connection. Usage: php parallel_worker.php deduct <orderId> | hide <variantId> | checkout <cartId> | edit <orderId> <version> <qty> | manual <userId> <productId> <qty> | manual-bundle <userId> <bundleId> <cardId> <variantId> | pay <orderId> <version> <userId> | number 0 | mailings 0 | reengage 0 | post <receiptId> <version> <userId> | stocktake-post <stocktakeId> <userId> | stocktake-chunk <stocktakeId> | return <returnId> <orderVersion> <version> <userId> | certificate-debit <certificateId> <kopecks> | certificate-issue <userId> <kopecks> | certificate-expire 0 0 | certificate-checkout <cartId> <shownKopecks> | certificate-adjust <certificateId> <kopecks> <userId> <version> | points-checkout <cartId> <shownPoints> <customerId> | points-adjust <customerId> <points> <userId> | points-cancel <orderId> <userId> | points-return <returnId> <orderVersion> <version> <userId> | points-edit <orderId> <version> <qty> | points-loyalty 0 | points-anonymize <customerId> | points-return-cancel <returnId> <version> <userId> | api-stock <tokenId> <sku> <stock> | api-put <token> <idempotencyKey> <sku> <stock> | exchange-check <sourceId> | manual-company <userId> <productId> <customerId> <companyId> | company-accept <customerId> <token> | company-demote <companyId> <memberId> <customerId> | company-checkout <cartId> <customerId> | credit-checkout <cartId> <customerId> | credit-checkout-traced <cartId> <customerId> | credit-switch <orderId> <userId> | automation <ruleId> <orderId> <trigger> <key> | staff-login <userId> | staff-recovery <userId> <code> (both with a shared file cache in SECURITY_CACHE_DIR); the points-* ones but the first two tell the attempts that were rolled back | complete <orderId> <userId>. Prints OK, INSUFFICIENT, CONFLICT (an order edit with a stale version), EXHAUSTED (a promo code ran out, 22.8) or REFUSED (the rules of a document).
 */

use App\Enums\AutomationTrigger;
use App\Enums\CertificateBasis;
use App\Enums\CompanyRole;
use App\Enums\OrderStatus;
use App\Enums\StockDocumentType;
use App\Exceptions\CartChangedException;
use App\Exceptions\CertificateException;
use App\Exceptions\CompanyException;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\EditStockShortageException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\LoyaltyException;
use App\Exceptions\ReturnException;
use App\Exceptions\SalesException;
use App\Exceptions\StaleDocumentException;
use App\Filament\Pages\Auth\Login;
use App\Jobs\PostStocktakeChunk;
use App\Models\ApiToken;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Automation\RuleRunner;
use App\Services\B2b\Credit\CreditService;
use App\Services\Certificates\CertificateExpiry;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificateService;
use App\Services\Certificates\IssueData;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\CompanyInvitationService;
use App\Services\Customers\Companies\CompanyMemberService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Import\HostResolver;
use App\Services\Integrations\Api\ApiStockWriter;
use App\Services\Integrations\Api\ApiWriteBudget;
use App\Services\Integrations\Exchange\ExchangeRunner;
use App\Services\Loyalty\LoyaltyAdjustments;
use App\Services\Loyalty\LoyaltyMaintenance;
use App\Services\Marketing\MarketingDispatcher;
use App\Services\Marketing\Reengagement;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentLedger;
use App\Services\Returns\ReturnService;
use App\Services\Stock\StockService;
use App\Services\Users\StaffAppAuthentication;
use App\Services\Variants\VariantService;
use App\Services\Warehouse\DocumentNumberGenerator;
use App\Services\Warehouse\ReceivingService;
use App\Services\Warehouse\StocktakeException;
use App\Services\Warehouse\StocktakePoster;
use App\Services\Warehouse\StocktakeService;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Support\FakeHostResolver;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/sales.php';
require_once __DIR__.'/manual_order.php';
require_once __DIR__.'/certificates.php';
require_once __DIR__.'/credit.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// The security actions share the counters and locks of the parent through one file cache directory.
if (is_string($shared = getenv('SECURITY_CACHE_DIR')) && $shared !== '') {
    config(['cache.default' => 'file', 'cache.stores.file.path' => $shared, 'cache.stores.file.lock_path' => $shared]);
    // The limiter was resolved at boot with the store of the tests.
    app()->forgetInstance(CacheRateLimiter::class);
    RateLimiter::clearResolvedInstances();
}

[, $action, $id] = $argv;
$extra = array_slice($argv, 3);

// A deadlock would be retried silently (NF-152): these actions tell that an attempt was rolled back.
if (in_array($action, ['points-cancel', 'points-return', 'points-edit', 'points-loyalty', 'points-anonymize', 'points-return-cancel', 'company-checkout', 'credit-checkout-traced'], true)) {
    Event::listen(TransactionRolledBack::class, function (): void {
        echo 'ROLLBACK ';
    });
}

$edit = function () use ($id, $extra): void {
    $order = Order::query()->with('items')->findOrFail((int) $id);
    $data = EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($order->items->first(), (int) $extra[1])]]);
    app(OrderEditor::class)->apply($order->id, (int) $extra[0], $data, User::query()->where('name', 'Редактор')->firstOrFail());
};

try {
    match ($action) {
        // staff-login <userId>: one wrong password posted to the login page of the panel (LJ-11). Tells the parent it
        // is about to post, then whether the password was checked or the attempt was refused by the lockout.
        'staff-login' => (function () use ($id, $shared): void {
            $email = User::query()->findOrFail((int) $id)->email;
            touch($shared.'/ready-'.getmypid());
            $errors = Livewire::test(Login::class)->set('data.email', $email)->set('data.password', 'wrong-password')->call('authenticate')->errors();
            echo str_contains((string) $errors->first('data.email'), mb_substr(__('security.errors.locked'), 0, 20)) ? 'LOCKED ' : 'CHECKED ';
        })(),
        // staff-recovery <userId> <code>: a recovery code spent at the second step (TF-05).
        'staff-recovery' => print (app(StaffAppAuthentication::class)->recoverable()->verifyRecoveryCode($extra[0], User::query()->findOrFail((int) $id)) ? 'SPENT ' : 'REJECTED '),
        // mailings 0: one run of `shop:mailings` (ML-03).
        'mailings' => app(MarketingDispatcher::class)->run(),
        // reengage 0: one run of `shop:reengage` (AC-04, TC-05).
        'reengage' => app(Reengagement::class)->run(),
        // number: the next number of a receipt.
        'number' => print (app(DocumentNumberGenerator::class)->next(StockDocumentType::Receipt)),
        // post <receiptId> <expectedVersion> <userId>: «Провести» of a receipt (RC-06).
        'post' => app(ReceivingService::class)->post((int) $id, (int) $extra[0], User::query()->findOrFail((int) $extra[1])),
        // return <returnId> <orderVersion> <returnVersion> <userId>: «Провести» of a return (RT-06).
        'return' => app(ReturnService::class)->post((int) $id, (int) $extra[0], (int) $extra[1], User::query()->findOrFail((int) $extra[2])),
        // company-accept <customerId> <token>: accepting an invitation (CO-07, NF-180).
        'company-accept' => app(CompanyInvitationService::class)->accept(Customer::query()->findOrFail((int) $id), $extra[0]),
        // company-demote <companyId> <memberId> <customerId>: a manager gives up the own role (CO-04, NF-180).
        'company-demote' => app(CompanyMemberService::class)->update(Customer::query()->findOrFail((int) $extra[1]), (int) $id, (int) $extra[0], ['role' => CompanyRole::Buyer]),
        // credit-checkout <cartId> <customerId>: a checkout on deferred payment at the limit (CR-04, NF-180).
        // credit-checkout-traced: the same, telling the attempts that were rolled back.
        'credit-checkout', 'credit-checkout-traced' => (function () use ($id, $extra): void {
            Auth::guard('customer')->setUser(Customer::query()->findOrFail((int) $extra[0]));
            request()->setLaravelSession(app('session.store'));
            app(ViewerContext::class)->actingAs(null);
            app(ViewerContext::class)->beginRequest();
            app(OrderService::class)->createFromCart(Cart::query()->findOrFail((int) $id), creditCheckoutData());
        })(),
        // credit-switch <orderId> <userId>: the editor moves an order to deferred payment (CR-08, NF-180).
        'credit-switch' => (function () use ($id, $extra): void {
            $order = Order::query()->with('items')->findOrFail((int) $id);
            $data = EditData::fromOrder($order)->with(['paymentMethod' => CreditService::KEY]);
            app(OrderEditor::class)->apply($order->id, (int) $order->version, $data, User::query()->findOrFail((int) $extra[0]));
        })(),
        // company-checkout <cartId> <customerId>: a checkout for a company (CO-05, CO-08): the memberships are read, the
        // parent is told, then the order is placed and waits for the parent's change.
        'company-checkout' => (function () use ($id, $extra): void {
            $customer = Customer::query()->findOrFail((int) $extra[0]);
            Auth::guard('customer')->setUser($customer);
            request()->setLaravelSession(app('session.store'));
            app(ViewerContext::class)->actingAs(null);
            app(ViewerContext::class)->beginRequest();
            echo app(CompanyAccess::class)->acting($customer) === null ? 'NONE ' : 'READ ';
            app(OrderService::class)->createFromCart(Cart::query()->findOrFail((int) $id), checkoutData());
        })(),
        // manual-company <userId> <productId> <customerId> <companyId>: a manual order for a company (CO-05, CO-08).
        'manual-company' => app(OrderEditor::class)->createManual(
            manualData([manualItem(Product::query()->findOrFail((int) $extra[0]))], ['customerId' => (int) $extra[1], 'companyId' => (int) $extra[2]]),
            User::query()->findOrFail((int) $id),
        ),
        'deduct' => app(StockService::class)->deductForOrder(Order::query()->findOrFail((int) $id)),
        'hide' => app(VariantService::class)->update(ProductVariant::query()->findOrFail((int) $id), ['is_active' => false]),
        'checkout' => app(OrderService::class)->createFromCart(Cart::query()->findOrFail((int) $id), checkoutData()),
        // bundle-checkout <cartId>: a checkout that also tells how many of its attempts were rolled back (a deadlock
        // would be retried silently, NF-142).
        'bundle-checkout' => (function () use ($id): void {
            Event::listen(TransactionRolledBack::class, function (): void {
                echo 'ROLLBACK ';
            });
            app(OrderService::class)->createFromCart(Cart::query()->findOrFail((int) $id), checkoutData());
        })(),
        // manual-bundle <userId> <bundleId> <cardId> <variantId>: a manual order of a bundle with that choice (BN-67).
        'manual-bundle' => (function () use ($id, $extra): void {
            Event::listen(TransactionRolledBack::class, function (): void {
                echo 'ROLLBACK ';
            });
            app(OrderEditor::class)->createManual(
                manualData([new EditItem(null, (int) $extra[0], null, 1, choice: [(int) $extra[1] => (int) $extra[2]])]),
                User::query()->findOrFail((int) $id),
            );
        })(),
        // pay <orderId> <expectedVersion> <userId>: «Отметить оплаченным» (PS-04).
        'pay' => app(PaymentLedger::class)->markPaid((int) $id, (int) $extra[0], User::query()->findOrFail((int) $extra[1])),
        // manual <userId> <productId> <qty>: one manual order of that staff member (DO-09).
        'manual' => app(OrderEditor::class)->createManual(
            manualData([manualItem(Product::query()->findOrFail((int) $extra[0]), (int) $extra[1])]),
            User::query()->findOrFail((int) $id),
        ),
        // edit <orderId> <expectedVersion> <qty of the first item>: one order editor save (24.5, OE-08).
        'edit' => $edit(),
        // points-cancel | points-return | points-edit: give points back while another process spends them (LP-18, LP-21).
        'points-cancel' => app(OrderService::class)->changeStatus(Order::query()->findOrFail((int) $id), OrderStatus::Cancelled, User::query()->findOrFail((int) $extra[0])),
        'points-return' => app(ReturnService::class)->post((int) $id, (int) $extra[0], (int) $extra[1], User::query()->findOrFail((int) $extra[2])),
        'points-edit' => $edit(),
        // points-return-cancel <returnId> <version> <userId>: «Отменить» a posted return (RT-09, LP-42).
        'points-return-cancel' => app(ReturnService::class)->cancel((int) $id, 'Ошибка', (int) $extra[0], User::query()->findOrFail((int) $extra[1])),
        // api-stock <tokenId> <sku> <stock>: one API stock write (API-07).
        'api-stock' => app(ApiStockWriter::class)->write(ApiToken::query()->findOrFail((int) $id), [(object) ['sku' => $extra[0], 'stock' => (int) $extra[1]]], new ApiWriteBudget),
        // api-put <token> <idempotencyKey> <sku> <stock>: a whole PUT /api/v1/stock request (API-10, NF-180); prints the
        // status and the body.
        'api-put' => (function () use ($id, $extra): void {
            $response = app(HttpKernel::class)->handle(Request::create('/api/v1/stock', 'PUT', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$id, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => $extra[0], 'REMOTE_ADDR' => '203.0.113.7',
            ], content: (string) json_encode(['items' => [['sku' => $extra[1], 'stock' => (int) $extra[2]]]])));
            echo $response->getStatusCode().' '.$response->getContent().' ';
        })(),
        // exchange-check <sourceId>: one look at a source (IX-06, NF-180); tells a request for the file. Shares the file
        // cache of the parent (SECURITY_CACHE_DIR), where the lock of the source is.
        'exchange-check' => (function () use ($id): void {
            app()->instance(HostResolver::class, new FakeHostResolver);
            Http::preventStrayRequests();
            Http::fake(function () {
                echo 'FETCHED ';

                return Http::response('', 304);
            });
            app(ExchangeRunner::class)->check((int) $id);
        })(),
        // points-loyalty 0: one run of the points step of `shop:loyalty` (LP-25).
        'points-loyalty' => app(LoyaltyMaintenance::class)->run(),
        // points-anonymize <customerId>: the anonymization against a points operation of the same customer (NF-154).
        'points-anonymize' => app(CustomerAnonymizer::class)->anonymize(Customer::query()->findOrFail((int) $id)),
        // stocktake-post <stocktakeId> <userId>: posting while another process changes the same stock (IV-09).
        'stocktake-post' => app(StocktakeService::class)->post(Stocktake::query()->findOrFail((int) $id), User::query()->findOrFail((int) $extra[0])),
        // stocktake-chunk <stocktakeId>: one link of the posting chain (IV-10).
        'stocktake-chunk' => (new PostStocktakeChunk((int) $id))->handle(app(StocktakePoster::class)),
        // certificate-debit <certificateId> <kopecks>: a debit for an order (GC-14, NF-152).
        'certificate-debit' => app(CertificateLedger::class)->redeem((int) $id, (int) $extra[0]),
        // certificate-checkout <cartId> <shownKopecks>: a checkout paid with the certificate of the cart; tells the
        // attempts that were rolled back, as a deadlock would be retried silently (GC-14, NF-152).
        'certificate-checkout' => (function () use ($id, $extra): void {
            Event::listen(TransactionRolledBack::class, function (): void {
                echo 'ROLLBACK ';
            });
            $data = checkoutData();
            app(OrderService::class)->createFromCart(Cart::query()->findOrFail((int) $id), new CheckoutData(...array_merge(get_object_vars($data), ['shownCertificate' => (int) $extra[0]])));
        })(),
        // points-checkout <cartId> <shownPoints> <customerId>: a checkout of a signed-in customer spending points
        // (LP-15, NF-152); tells the attempts that were rolled back.
        'points-checkout' => (function () use ($id, $extra): void {
            Event::listen(TransactionRolledBack::class, function (): void {
                echo 'ROLLBACK ';
            });
            Auth::guard('customer')->setUser(Customer::query()->findOrFail((int) $extra[1]));
            request()->setLaravelSession(app('session.store'));
            app(ViewerContext::class)->actingAs(null);
            app(ViewerContext::class)->beginRequest();
            $data = checkoutData();
            app(OrderService::class)->createFromCart(Cart::query()->findOrFail((int) $id), new CheckoutData(...array_merge(get_object_vars($data), ['shownPoints' => (int) $extra[0]])));
        })(),
        // points-adjust <customerId> <points> <userId>: a manual operation (LP-30).
        'points-adjust' => app(LoyaltyAdjustments::class)->adjust(User::query()->findOrFail((int) $extra[1]), (int) $id, (int) $extra[0], 'Параллельно'),
        // complete <orderId> <userId>: «Выполнен» (LP-42, NF-152); tells the attempts that were rolled back.
        'complete' => (function () use ($id, $extra): void {
            Event::listen(TransactionRolledBack::class, function (): void {
                echo 'ROLLBACK ';
            });
            app(OrderService::class)->changeStatus(Order::query()->findOrFail((int) $id), OrderStatus::Completed, User::query()->findOrFail((int) $extra[0]));
        })(),
        // automation <ruleId> <orderId> <trigger> <eventKey>: one job of a rule (AR-05).
        'automation' => app(RuleRunner::class)->run((int) $id, AutomationTrigger::from($extra[1]), 'order', (int) $extra[0], $extra[2]),
        // certificate-adjust <certificateId> <kopecks> <userId> <expectedVersion>: a correction of the balance (GC-26).
        'certificate-adjust' => app(CertificateService::class)->adjust(
            User::query()->findOrFail((int) $extra[1]), GiftCertificate::query()->findOrFail((int) $id), (int) $extra[0], 'Параллельно', (int) $extra[2],
        ),
        // certificate-expire 0 0: one expiry step of `shop:loyalty` (GC-25).
        'certificate-expire' => app(CertificateExpiry::class)->run(),
        // certificate-issue <userId> <kopecks>: an issue under the daily limit (GC-08).
        'certificate-issue' => app(CertificateService::class)->issue(
            User::query()->findOrFail((int) $id),
            new IssueData((int) $extra[0], CertificateBasis::Gift, 'Параллельно'),
        ),
    };

    echo 'OK';
} catch (ConcurrentEditException|StaleDocumentException) {
    echo 'CONFLICT';
} catch (InsufficientStockException|EditStockShortageException) {
    echo 'INSUFFICIENT';
} catch (StocktakeException|ReturnException|CertificateException|LoyaltyException|CompanyException) {
    echo 'REFUSED';
} catch (CartChangedException $e) {
    echo in_array(__('promo.messages.exhausted'), $e->reasons, true) ? 'EXHAUSTED' : 'CHANGED';
} catch (SalesException) {
    echo 'REFUSED';
}
