<?php

declare(strict_types=1);

use App\Enums\GiftCertificateStatus;
use App\Enums\OrderStatus;
use App\Models\Cart;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificateService;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/bundles.php';

/**
 * NF-152: two PHP processes on one certificate (MySQL only; SQLite ignores FOR UPDATE). The second waits for the row
 * lock and sees the committed balance.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && $this->committedFixtures) {
        Artisan::call('migrate:fresh');
    }
});

/**
 * Commits the fixtures, runs `$parent` in an open transaction and the worker beside it; `$then` runs in the same
 * transaction once the worker is waiting.
 *
 * @param  list<int>  $extra  more arguments of the worker
 */
function raceCertificate(object $test, Closure $parent, string $action, int $id, int $amount, array $extra = [], ?Closure $then = null): string
{
    DB::commit();
    $test->committedFixtures = true;

    DB::beginTransaction();
    $parent();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), $action, (string) $id, (string) $amount, ...array_map(strval(...), $extra)], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();

    if ($then !== null) {
        $then();
    }

    DB::commit();
    $child->wait();

    return $child->getOutput();
}

it('lets only one of two concurrent debits spend the same money', function (): void {
    certificatesOn();
    $certificate = issueCertificate();

    $output = raceCertificate($this, fn () => app(CertificateLedger::class)->redeem($certificate->id, 70000), 'certificate-debit', $certificate->id, 70000);

    expect($output)->toBe('REFUSED')
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('300.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('lets both debits through when the money is enough', function (): void {
    certificatesOn();
    $certificate = issueCertificate();

    $output = raceCertificate($this, fn () => app(CertificateLedger::class)->redeem($certificate->id, 40000), 'certificate-debit', $certificate->id, 60000);

    expect($output)->toBe('OK')
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('0.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('holds the daily limit between two concurrent issues', function (): void {
    certificatesOn(['certificate_daily_issue_limit' => 1500]);
    $admin = User::factory()->admin()->create();

    $output = raceCertificate($this, fn () => issueCertificate(['amount' => 100000], $admin), 'certificate-issue', $admin->id, 100000);

    expect($output)->toBe('REFUSED')->and(GiftCertificate::query()->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

function certificateCartOf(GiftCertificate $certificate, ?Product $product = null): Cart
{
    $cart = cartWith($product ?? sellable(['base_price' => '700.00']));
    $cart->forceFill(['gift_certificate_id' => $certificate->id])->save();

    return $cart;
}

it('gives one of two checkouts on one certificate the money and tells the other the balance changed (GC-14, NF-152)', function (): void {
    sales(['min_order_amount' => 0, 'stock_tracking' => true]);
    certificatesOn();
    $certificate = issueCertificate();
    $first = certificateCartOf($certificate);
    $second = certificateCartOf($certificate);

    $output = raceCertificate($this, fn () => app(OrderService::class)->createFromCart($first, checkoutData()), 'certificate-checkout', $second->id, 70000);

    expect($output)->toContain('CHANGED')
        ->and(Order::query()->count())->toBe(1)
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('300.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('makes a checkout wait for a staff correction and refuse the old amount (GC-14, NF-152)', function (): void {
    sales(['min_order_amount' => 0]);
    certificatesOn();
    $certificate = issueCertificate();
    $cart = certificateCartOf($certificate);
    $admin = User::factory()->admin()->create();

    $output = raceCertificate($this, fn () => app(CertificateService::class)->adjust($admin, $certificate->refresh(), -80000, 'Тест', $certificate->version), 'certificate-checkout', $cart->id, 70000);

    expect($output)->toContain('CHANGED')->and(Order::query()->count())->toBe(0)
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('200.00');
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('runs a checkout of a bundle beside an edit that returns money to the same certificate, without a deadlock (NF-152)', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    bundlesOn();
    certificatesOn();
    $turka = sellable(['name' => 'Турка', 'stock_qty' => 10, 'base_price' => '1000.00']);
    $spoon = sellable(['name' => 'Ложка', 'stock_qty' => 10, 'base_price' => '1000.00']);
    $bundle = makeBundle([[$turka, 1], [$spoon, 1]]);
    $certificate = issueCertificate(['amount' => 1000000]);
    $admin = User::factory()->admin()->create();
    $order = app(OrderService::class)->createFromCart(certificateCartOf($certificate, $spoon->refresh()), checkoutData());
    $cart = certificateCartOf($certificate, $bundle->refresh());
    $shown = app(CartService::class)->summary($cart)->itemsTotal;
    $edit = function () use ($order, $admin): void {
        $order = $order->refresh()->load('items');
        $data = EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($order->items->first(), 2)], 'redeemCertificate' => true]);
        app(OrderEditor::class)->apply($order->id, (int) $order->version, $data, $admin);
    };

    $output = raceCertificate($this, $edit, 'certificate-checkout', $cart->id, $shown);

    expect($output)->toBe('OK')
        ->and(Order::query()->count())->toBe(2)
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('does not deadlock a raising correction with a debit by the same staff member (NF-152, D-345)', function (): void {
    certificatesOn();
    $admin = User::factory()->admin()->create();
    $certificate = issueCertificate([], $admin);

    // The debit holds the certificate and writes its journal row only after the correction is waiting.
    $output = raceCertificate(
        $this,
        fn () => app(CertificateLedger::class)->lock($certificate->id),
        'certificate-adjust',
        $certificate->id,
        5000,
        [$admin->id, 1],
        fn () => app(CertificateLedger::class)->redeem($certificate->id, 70000, null, $admin->id),
    );

    expect($output)->toBe('OK')
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('350.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('lets an order cancel and the expiry step meet on one certificate (GC-21, GC-24, GC-25)', function (): void {
    sales(['min_order_amount' => 0]);
    certificatesOn(['certificate_restore_days' => 30]);
    $admin = User::factory()->admin()->create();
    $certificate = issueCertificate(['amount' => 100000]);
    $order = app(OrderService::class)->createFromCart(certificateCartOf($certificate), checkoutData());
    // The term has passed with 300 left on it: the expiry step is due, and the cancel brings 700 back.
    GiftCertificate::query()->whereKey($certificate->id)->update(['expires_at' => now()->subDay()]);

    $output = raceCertificate($this, fn () => app(OrderService::class)->changeStatus($order->fresh(), OrderStatus::Cancelled, $admin), 'certificate-expire', 0, 0);

    $certificate = GiftCertificate::query()->findOrFail($certificate->id);
    // The cancel burnt the lapsed 300 and extended the term for the 700; the step then found nothing to expire.
    expect($output)->toBe('OK')
        ->and($certificate->balance)->toBe('700.00')
        ->and($certificate->status)->toBe(GiftCertificateStatus::Active)
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([])
        ->and(app(CertificateAudit::class)->brokenOrders([$order->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');
