<?php

declare(strict_types=1);

use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Enums\OrderStatus;
use App\Exceptions\CertificateException;
use App\Filament\Pages\Liabilities;
use App\Filament\Resources\GiftCertificates\Pages\ViewGiftCertificate;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Jobs\SendCertificateReminder;
use App\Jobs\SendGiftCertificate;
use App\Mail\CertificateExpiringMail;
use App\Mail\GiftCertificateMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificatePayments;
use App\Services\Certificates\CertificateService;
use App\Services\Export\OrderPdfRenderer;
use App\Services\Export\OrdersExporter;
use App\Services\Export\ReturnsExporter;
use App\Services\Notifications\Messages\NewRequestMessage;
use App\Services\Reports\CertificateLiabilities;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use App\Services\Telegram\CustomerTelegramMessageBuilder;
use App\Settings\LegalSettings;
use App\Support\Money;
use App\Support\OrderTenderLines;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';
require_once __DIR__.'/../../Support/customers.php';

beforeEach(function (): void {
    sales(['min_order_amount' => 0]);
    certificatesOn();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

/** An order of `$rubles` with `$kopecks` of it paid with a certificate. */
function tenderOrder(string $rubles = '1000.00', int $kopecks = 40000): Order
{
    $certificate = issueCertificate(['amount' => $kopecks]);
    $order = paidOrder($rubles);
    $payments = app(CertificatePayments::class);
    $actor = User::factory()->admin()->create();
    $quote = $payments->lookup($actor, $order, certificateCode($certificate), '10.0.0.1');

    return $payments->redeemByStaff($order->id, (int) $order->version, $certificate->id, $quote->amount, $actor);
}

it('shows the certificate lines on the order card, the print view, the PDF, the messages and the thanks page (GC-16)', function (): void {
    $order = tenderOrder();
    $paid = __('certificates.tender.paid', ['code' => $order->giftCertificate->maskedCode()]);

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->assertSee($paid)->assertSee(__('certificates.order.link', ['number' => $order->giftCertificate->number]));
    $this->get(route('admin.orders.print', $order))->assertOk()->assertSee($paid);
    expect((new NewRequestMessage)->render($order->fresh(['items'])))->toContain($paid)->toContain(__('certificates.tender.due'));

    expect((new OrderPlacedCustomerMail($order->fresh(['items'])))->render())->toContain($order->giftCertificate->maskedCode());

    // The «Спасибо» page, the Telegram message to the buyer and the PDF document.
    $this->get(route('order.thanks', ['uuid' => $order->uuid]))->assertOk()->assertSee($paid)->assertSee(__('certificates.tender.due'));
    expect(app(CustomerTelegramMessageBuilder::class)->created($order->fresh(['items'])))->toContain($paid);

    $html = '';
    View::composer('pdf.document', function ($view) use (&$html): void {
        static $rendering = false;

        if (! $rendering) {
            $rendering = true;
            $html = view('pdf.document', $view->getData())->render();
        }
    });
    expect(app(OrderPdfRenderer::class)->document($order->fresh()))->toStartWith('%PDF-')
        ->and($html)->toContain($paid, __('certificates.tender.due'));

    // The account of the buyer.
    $customer = Customer::factory()->create();
    $order->forceFill(['customer_id' => $customer->id])->save();
    signInCustomer($this, $customer);
    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertSee($paid)->assertSee(__('certificates.tender.due'));
});

it('warns on the card of a voided certificate (GC-21)', function (): void {
    $order = tenderOrder();
    $order->giftCertificate->forceFill(['status' => GiftCertificateStatus::Voided])->save();

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])->assertSee(__('certificates.order.voided'));
});

it('forms no invoice for an order the certificate covers whole (GC-16, CX-10)', function (): void {
    $legal = app(LegalSettings::class);
    $legal->bank_name = 'Банк';
    $legal->account = '40702810000000000001';
    $legal->bik = '044525225';
    $legal->corr_account = '30101810400000000225';
    $legal->save();
    $covered = tenderOrder('400.00');
    $partly = tenderOrder();

    expect($legal->refresh()->hasBankRequisites())->toBeTrue()
        ->and(app(OrderPdfRenderer::class)->unavailableReason($covered))->toBe(__('pdf.document.covered_by_certificate'))
        ->and(app(OrderPdfRenderer::class)->unavailableReason($partly))->toBeNull();
    $this->get(route('admin.orders.pdf', $covered))->assertStatus(409);
    $this->get(route('admin.orders.pdf', $partly))->assertOk();
});

it('offers the card actions only to who may, and returns the payment from the card (GC-18)', function (): void {
    $order = tenderOrder();

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->assertActionVisible('detach_certificate')
        ->assertActionVisible('pay_with_certificate')
        ->callAction('detach_certificate')
        ->assertHasNoActionErrors();
    expect($order->refresh()->certificate_amount)->toBe('0.00');

    certificatesOn(['certificates_enabled' => false]);
    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->assertActionHidden('pay_with_certificate')->assertActionHidden('detach_certificate');
});

it('adds a certificate to a manual order without keeping its code (GC-18, NF-153)', function (): void {
    manualOrders();
    $certificate = issueCertificate(['amount' => 40000]);
    $code = certificateCode($certificate);

    $page = Livewire::test(CreateOrder::class)
        ->callAction(TestAction::make('addCertificate')->schemaComponent(true, 'form'), ['code' => $code]);
    expect($page->get('certificateId'))->toBe($certificate->id)->and(json_encode($page->snapshot))->not->toContain($code);
});

it('offers the top-up in the editor only for a usable certificate with money (GC-20)', function (): void {
    $certificate = issueCertificate(['amount' => 90000]);
    $order = paidOrder('1000.00');
    $payments = app(CertificatePayments::class);
    $quote = $payments->lookup($this->admin, $order, certificateCode($certificate), '10.0.0.2');
    $order = $payments->redeemByStaff($order->id, (int) $order->version, $certificate->id, $quote->amount, $this->admin);

    Livewire::test(EditOrderContents::class, ['record' => $order->uuid])->assertFormFieldDoesNotExist('redeem_certificate');

    app(CertificateLedger::class)->post($certificate->id, CertificateOperation::Adjust, 50000);
    Livewire::test(EditOrderContents::class, ['record' => $order->uuid])
        ->assertFormFieldExists('redeem_certificate')->assertFormSet(['redeem_certificate' => false]);
});

it('queues the certificate letter once in ten minutes and sends it with the PDF (GC-31)', function (): void {
    Queue::fake();
    $certificate = issueCertificate(['recipientEmail' => 'friend@example.test', 'recipientName' => 'Анна']);
    $service = app(CertificateService::class);

    $service->send($this->admin, $certificate);
    expect(fn () => $service->send($this->admin, $certificate->refresh()))->toThrow(CertificateException::class);
    Queue::assertPushed(SendGiftCertificate::class, 1);
    expect(serialize(Queue::pushed(SendGiftCertificate::class)->first()))->not->toContain(certificateCode($certificate))
        ->and($certificate->refresh()->sent_email)->toBe('friend@example.test');

    $this->travel(11)->minutes();
    $service->send($this->admin, $certificate->refresh());

    Mail::fake();
    app()->call([new SendGiftCertificate($certificate->id), 'handle']);
    Mail::assertSent(GiftCertificateMail::class, function (GiftCertificateMail $mail) use ($certificate): bool {
        return $mail->hasTo('friend@example.test') && count($mail->attachments()) === 1
            && str_contains($mail->render(), app(CertificateCode::class)->format(certificateCode($certificate)));
    });
});

it('lets only who may reveal send, masking the address for the others (GC-31, GC-32)', function (): void {
    Queue::fake();
    $certificate = issueCertificate(['recipientEmail' => 'friend@example.test']);
    app(CertificateService::class)->send($this->admin, $certificate);
    $manager = User::factory()->manager()->create();

    expect(fn () => app(CertificateService::class)->send($manager, $certificate->refresh()))->toThrow(AuthorizationException::class);
    $this->actingAs($manager);
    Livewire::test(ViewGiftCertificate::class, ['record' => $certificate->id])->assertActionHidden('send')->assertSee('f***@example.test');
});

it('reminds once about a term that ends soon, after ten o\'clock (GC-25)', function (): void {
    Queue::fake();
    $soon = issueCertificate(['recipientEmail' => 'soon@example.test', 'expiresAt' => now()->addDays(5)]);
    issueCertificate(['recipientEmail' => 'later@example.test', 'expiresAt' => now()->addDays(60)]);
    issueCertificate(['expiresAt' => now()->addDays(5)]);

    $this->travelTo(now()->addDay()->setTime(9, 0));
    $this->artisan('shop:loyalty')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->travelTo(now()->setTime(11, 0));
    $this->artisan('shop:loyalty')->assertSuccessful();
    $this->artisan('shop:loyalty')->assertSuccessful();
    Queue::assertPushed(SendCertificateReminder::class, 1);
    expect($soon->refresh()->expiry_notified_at)->not->toBeNull();

    Mail::fake();
    app()->call([new SendCertificateReminder($soon->id), 'handle']);
    Mail::assertSent(CertificateExpiringMail::class, fn (CertificateExpiringMail $mail): bool => $mail->hasTo('soon@example.test')
        && ! str_contains($mail->render(), certificateCode($soon)));
});

it('lists only the customer\'s own certificates in the cabinet, without codes (GC-35)', function (): void {
    $owner = Customer::factory()->create();
    $mine = issueCertificate(['amount' => 70000, 'customerId' => $owner->id]);
    $bearer = issueCertificate();
    signInCustomer($this, $owner);

    $this->get(route('account'))->assertOk()->assertSee(route('customer.certificates'));
    $code = certificateCode($mine);
    DB::enableQueryLog();
    $this->get(route('customer.certificates'))->assertOk()
        ->assertSee($mine->maskedCode())->assertDontSee($bearer->maskedCode())->assertDontSee($code);
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'gift_certificate'))->count())->toBe(2);
});

it('has no cabinet section for a customer without a bound certificate (GC-35)', function (): void {
    issueCertificate(['customerId' => Customer::factory()->create()->id]);
    signInCustomer($this, Customer::factory()->create());

    $this->get(route('account'))->assertOk()->assertDontSee(route('customer.certificates'));
    $this->get(route('customer.certificates'))->assertNotFound();
});

it('reports what certificates paid in the sales report and keeps revenue (GC-33)', function (): void {
    $order = tenderOrder();
    $order->forceFill(['status' => OrderStatus::Confirmed])->save();

    app(SalesReportBuilder::class)->recalculate($order->created_at->format('Y-m-d'));
    $totals = app(SalesReportQuery::class)->totals(ReportPeriod::make('today'));

    expect($totals['certificate'])->toBe(40000)->and($totals['revenue'])->toBe(100000)->and($totals['discount'])->toBe(0);
});

it('counts the obligations from the journal in four queries (GC-33)', function (): void {
    tenderOrder();
    $blocked = issueCertificate(['amount' => 20000]);
    $blocked->forceFill(['status' => GiftCertificateStatus::Blocked])->save();

    $voided = issueCertificate(['amount' => 30000]);
    $voided->forceFill(['status' => GiftCertificateStatus::Voided])->save();

    DB::enableQueryLog();
    $result = app(CertificateLiabilities::class)->for(ReportPeriod::make('today'));

    expect(count(DB::getQueryLog()))->toBe(4)
        ->and($result['voided'])->toBe(30000)
        ->and($result['issued']['count'])->toBe(3)->and($result['issued']['amount'])->toBe(90000)
        ->and($result['redeemed'])->toBe(40000)
        ->and($result['outstanding'])->toBe(['count' => 1, 'amount' => 20000]);

    Livewire::test(Liabilities::class)->assertOk()->assertSee(__('reports.liabilities.outstanding'))->assertSee(Money::format(20000));
    certificatesOn(['certificates_enabled' => false]);
    expect(Liabilities::canAccess())->toBeFalse();
});

it('adds the certificate columns to the exports of orders and returns (GC-23, GC-34)', function (): void {
    $order = tenderOrder();
    $header = function (string $class) {
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        app($class)->export([], $path);
        $rows = array_values(returnsXlsx($path))[0];
        unlink($path);

        return $rows;
    };

    $rows = $header(OrdersExporter::class);
    expect($rows[0])->toContain(__('admin_orders.export.columns.certificate_amount'), __('admin_orders.export.columns.to_pay'));
    expect(array_map(fn (mixed $v): string => (string) $v, $rows[1]))->toContain('400', '600');

    certificatesOn(['certificates_enabled' => false]);
    app()->forgetScopedInstances();
    expect($header(OrdersExporter::class)[0])->not->toContain(__('admin_orders.export.columns.to_pay'))
        ->and($header(ReturnsExporter::class)[0])->not->toContain(__('returns.export.columns.certificate_refund'));
});

it('asks nothing of certificates for an order without one (NF-151)', function (): void {
    $order = paidOrder('1000.00')->load('items');
    DB::enableQueryLog();

    OrderTenderLines::for($order);
    app(CertificatePayments::class)->restoreAll($order, 'x', null);

    expect(DB::getQueryLog())->toBe([]);
});
