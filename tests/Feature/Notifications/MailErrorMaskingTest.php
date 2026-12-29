<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/reviews.php';

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Enums\OrderStatus;
use App\Enums\StaffSecurityNotice;
use App\Enums\StockDocumentStatus;
use App\Enums\VerificationPurpose;
use App\Jobs\SendApiTokenNotice;
use App\Jobs\SendAutomationNotice;
use App\Jobs\SendCertificateReminder;
use App\Jobs\SendCompanyInvitation;
use App\Jobs\SendCompanyOrderNotices;
use App\Jobs\SendCreditDigest;
use App\Jobs\SendCreditReminder;
use App\Jobs\SendExchangeAlert;
use App\Jobs\SendGiftCertificate;
use App\Jobs\SendMailNotification;
use App\Jobs\SendOrderChangedMail;
use App\Jobs\SendOrderPaymentMail;
use App\Jobs\SendOrderReturnMail;
use App\Jobs\SendOrderTrackingMail;
use App\Jobs\SendPhoneVerificationAlert;
use App\Jobs\SendPointsExpiryReminder;
use App\Jobs\SendPriceListNotice;
use App\Jobs\SendReviewNotification;
use App\Jobs\SendReviewRequest;
use App\Jobs\SendShipmentMail;
use App\Jobs\SendStaffSecurityNotice;
use App\Jobs\SendWebhookAlert;
use App\Jobs\SendWholesaleApplicationNotification;
use App\Mail\BackInStockMail;
use App\Mail\CustomerAccountExistsMail;
use App\Mail\CustomerCodeGuessingMail;
use App\Mail\CustomerCodeMail;
use App\Mail\CustomerEmailChangedMail;
use App\Mail\CustomerExportReadyMail;
use App\Mail\ReviewAuthorMail;
use App\Mail\TelegramLinkedMail;
use App\Mail\WholesaleDecisionMail;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Models\OrderReturn;
use App\Models\Review;
use App\Models\User;
use App\Models\WholesaleApplication;
use App\Services\Notifications\MailDeliveryException;
use Filament\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

const SECRET_EMAIL = 'secret.person@example.com';

/** A mailer whose every send fails with the given error, as an SMTP server that quotes the recipient does. */
function failingMailer(Throwable $error): void
{
    Mail::extend('failing', fn () => new class($error) extends AbstractTransport
    {
        public function __construct(private readonly Throwable $error)
        {
            parent::__construct();
        }

        protected function doSend(SentMessage $message): void
        {
            throw $this->error;
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });
    Mail::purge('failing');
    config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing'], 'queue.default' => 'database', 'app.debug' => false]);
}

/** Every log line with the whole exception chain of its context. */
function captureLog(ArrayObject $log): void
{
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($log): void {
        $log[] = $event->message.' '.implode(' ', array_map(
            fn (mixed $value): string => $value instanceof Throwable ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE),
            $event->context,
        ));
    });
}

/** @return list<string> the `failed_jobs.exception` of the jobs after the worker has used up their attempts */
function workUntilFailed(): array
{
    foreach (range(1, 4) as $attempt) {
        test()->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
        test()->travel(10)->minutes();
    }

    expect(DB::table('jobs')->count())->toBe(0);

    return DB::table('failed_jobs')->pluck('exception')->all();
}

$queuedMailables = [
    'back in stock' => [BackInStockMail::class, fn () => new BackInStockMail('Товар', null, 'https://shop.test/p', null)],
    'account exists' => [CustomerAccountExistsMail::class, fn () => new CustomerAccountExistsMail],
    'code guessing' => [CustomerCodeGuessingMail::class, fn () => new CustomerCodeGuessingMail],
    'code' => [CustomerCodeMail::class, fn () => new CustomerCodeMail(VerificationPurpose::cases()[0], '123456', 10, 'Покупатель')],
    'email changed' => [CustomerEmailChangedMail::class, fn () => new CustomerEmailChangedMail('n***@example.com')],
    'export ready' => [CustomerExportReadyMail::class, fn () => new CustomerExportReadyMail('Покупатель', 'PDF', 'https://shop.test/e', '01.01.2027 10:00')],
    'review author' => [ReviewAuthorMail::class, fn () => new ReviewAuthorMail(Review::factory()->create()->id, 'published')],
    'telegram linked' => [TelegramLinkedMail::class, fn () => new TelegramLinkedMail('@someone', false)],
    'wholesale decision' => [WholesaleDecisionMail::class, fn () => new WholesaleDecisionMail('Покупатель', false, null, [], 'Причина', 'https://shop.test/w')],
];

$sends = array_map(
    fn (array $mailable): array => [fn () => Mail::to(SECRET_EMAIL)->queue($mailable[1]())],
    $queuedMailables,
) + [
    'order placed job' => [fn () => dispatch(new SendMailNotification(newOrder(['customer_email' => SECRET_EMAIL])->id, SendMailNotification::CUSTOMER_PLACED))],
    'order status job' => [fn () => dispatch(new SendMailNotification(newOrder(['customer_email' => SECRET_EMAIL])->id, SendMailNotification::CUSTOMER_STATUS, null, OrderStatus::Confirmed->value))],
    'shop order job' => [fn () => dispatch(new SendMailNotification(newOrder()->id, SendMailNotification::SHOP_NEW, SECRET_EMAIL))],
    'order changed job' => [fn () => dispatch(new SendOrderChangedMail(newOrder(['customer_email' => SECRET_EMAIL])->id, 100, 200))],
    'order payment job' => [fn () => payments(['payment_notify_partial' => true]) && dispatch(new SendOrderPaymentMail(newOrder(['customer_email' => SECRET_EMAIL])->id, false, 100, 100, 200))],
    'order tracking job' => [fn () => desk(['tracking_enabled' => true]) && dispatch(new SendOrderTrackingMail(newOrder(['customer_email' => SECRET_EMAIL, 'tracking_number' => 'RA123456RU'])->id, 'RA123456RU'))],
    'shipment job' => [function (): void {
        shipmentShop();
        dispatch(new SendShipmentMail(newOrder(['customer_email' => SECRET_EMAIL])->id, true));
    }],
    'order return job' => [function (): void {
        warehouse(['returns_enabled' => true, 'returns_notify_customer' => true]);
        $return = OrderReturn::factory()->create(['order_id' => newOrder(['customer_email' => SECRET_EMAIL])->id]);
        $return->forceFill(['status' => StockDocumentStatus::Posted, 'posted_at' => now()])->save();
        dispatch(new SendOrderReturnMail($return->id));
    }],
    'phone alert job' => [fn () => dispatch(new SendPhoneVerificationAlert(SendPhoneVerificationAlert::TOPIC_PROVIDER_FAILURE, SendPhoneVerificationAlert::MAIL, SECRET_EMAIL, ['kind' => 'x']))],
    'wholesale application job' => [fn () => dispatch(new SendWholesaleApplicationNotification(WholesaleApplication::factory()->create()->id, SendWholesaleApplicationNotification::MAIL, SECRET_EMAIL))],
    'review shop job' => [fn () => reviewsOn() && dispatch(new SendReviewNotification(Review::factory()->create()->id, SendReviewNotification::MAIL, SECRET_EMAIL))],
    'review request job' => [fn () => reviewsOn(['requests_enabled' => true]) && dispatch(new SendReviewRequest(boughtOrder(sellable(), null, ['customer_email' => SECRET_EMAIL, 'review_request_allowed' => true])->id))],
    'certificate letter job' => [function (): void {
        certificatesOn();
        $certificate = issueCertificate(['recipientEmail' => SECRET_EMAIL]);
        // As «Отправить» records it: the job writes to the recorded address.
        $certificate->forceFill(['sent_at' => now(), 'sent_email' => SECRET_EMAIL])->save();
        dispatch(new SendGiftCertificate($certificate->id));
    }],
    'certificate reminder job' => [function (): void {
        certificatesOn();
        dispatch(new SendCertificateReminder(issueCertificate(['recipientEmail' => SECRET_EMAIL, 'expiresAt' => now()->addDays(5)])->id));
    }],
    'staff security notice job' => [function (): void {
        dispatch(new SendStaffSecurityNotice(User::factory()->create(['email' => SECRET_EMAIL])->id, StaffSecurityNotice::Enabled, ['at' => '01.01.2027']));
    }],
    'api token notice job' => [fn () => dispatch(new SendApiTokenNotice(SendApiTokenNotice::MAIL, SECRET_EMAIL, ['name' => 'x', 'prefix' => 'shp_abcd', 'date' => '01.01.2027']))],
    'price list notice job' => [fn () => dispatch(new SendPriceListNotice(SendPriceListNotice::MAIL, SECRET_EMAIL, ['name' => 'x', 'date' => '01.01.2027']))],
    'credit reminder job' => [function (): void {
        creditOn(['credit_reminders' => true]);
        $customer = makeCustomer(['email' => SECRET_EMAIL]);
        $order = newOrder();
        $order->forceFill(['customer_id' => $customer->id, 'credit_account_id' => creditAccount($customer)->id, 'payment_due_at' => now()->addDay()])->save();
        dispatch(new SendCreditReminder($order->id, $customer->id, 'before'));
    }],
    'credit digest job' => [fn () => dispatch(new SendCreditDigest(SendCreditDigest::MAIL, SECRET_EMAIL, ['count' => '1', 'amount' => '1']))],
    'automation notice job' => [fn () => dispatch(new SendAutomationNotice(SendAutomationNotice::MAIL, SECRET_EMAIL, 'x', '', ['x'], null, false))],
    'company invitation job' => [function (): void {
        $member = CompanyMember::factory()->create(['customer_id' => null, 'status' => CompanyMemberStatus::Invited, 'invited_email' => SECRET_EMAIL, 'joined_at' => null]);
        dispatch(new SendCompanyInvitation($member->id));
    }],
    'company order notice job' => [function (): void {
        companiesOn();
        $company = CustomerCompany::factory()->create();
        $owner = makeCustomer(['email' => SECRET_EMAIL]);
        CompanyMember::factory()->create(['customer_company_id' => $company->id, 'customer_id' => $owner->id, 'role' => CompanyRole::Owner, 'status' => CompanyMemberStatus::Active, 'notify_on_orders' => true]);
        $buyer = makeCustomer();
        CompanyMember::factory()->create(['customer_company_id' => $company->id, 'customer_id' => $buyer->id, 'role' => CompanyRole::Buyer, 'status' => CompanyMemberStatus::Active]);
        $order = newOrder();
        $order->forceFill(['customer_id' => $buyer->id, 'customer_company_id' => $company->id])->save();
        dispatch(new SendCompanyOrderNotices($order->id));
    }],
    'exchange alert job' => [fn () => dispatch(new SendExchangeAlert(SendExchangeAlert::MAIL, SECRET_EMAIL, ['event' => 'halted', 'name' => 'x', 'detail' => 'x']))],
    'webhook alert job' => [fn () => dispatch(new SendWebhookAlert(SendWebhookAlert::MAIL, SECRET_EMAIL, ['name' => 'x', 'host' => 'hooks.example.com', 'reason' => 'x', 'error' => 'x']))],
    'staff password reset notification' => [function (): void {
        $notification = new ResetPassword('token');
        $notification->url = 'https://shop.test/reset';
        User::factory()->create(['email' => SECRET_EMAIL])->notify($notification);
    }],
];

// Queued mailables and notifications are found by their class, jobs by the calls in their source; each one found must
// be listed here, by hand, next to a send in the dataset above.
it('has a hand-listed case for every queued class of the application that sends mail', function () use ($queuedMailables): void {
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), strlen(app_path()) + 1, -4));

        if ($file->getExtension() !== 'php' || ! class_exists($class) || ! is_subclass_of($class, ShouldQueue::class)) {
            continue;
        }

        $sends = is_subclass_of($class, Mailable::class) || is_subclass_of($class, Notification::class)
            || preg_match('/\\bMail::|Notification::send(Now)?\\(|->notify(Now)?\\(/', (string) file_get_contents($file->getPathname())) === 1;

        if ($sends) {
            $found[] = $class;
        }
    }

    expect($found)->toEqualCanonicalizing([
        ...array_column($queuedMailables, 0),
        SendMailNotification::class,
        SendCompanyInvitation::class,
        SendCompanyOrderNotices::class,
        SendCertificateReminder::class,
        SendGiftCertificate::class,
        SendOrderChangedMail::class,
        SendOrderPaymentMail::class,
        SendOrderReturnMail::class,
        SendOrderTrackingMail::class,
        SendPhoneVerificationAlert::class,
        SendPointsExpiryReminder::class,
        SendReviewNotification::class,
        SendShipmentMail::class,
        SendStaffSecurityNotice::class,
        SendWebhookAlert::class,
        SendExchangeAlert::class,
        SendAutomationNotice::class,
        SendApiTokenNotice::class,
        SendPriceListNotice::class,
        SendCreditReminder::class,
        SendCreditDigest::class,
        SendWholesaleApplicationNotification::class,
    ]);
});

it('leaves no full address in the log or in failed_jobs (NF-15)', function (Closure $send): void {
    notif();
    failingMailer(new TransportException('Expected response code "250" but got code "550", with message "550 5.1.1 <'.SECRET_EMAIL.'>: Recipient address rejected".'));
    captureLog($log = new ArrayObject);

    $send();
    $failed = workUntilFailed();

    expect($failed)->toHaveCount(1)
        ->and($failed[0])->toContain('TransportException')->toContain('<s***@example.com>: Recipient address rejected')->not->toContain('secret.person')
        ->and(implode("\n", $log->getArrayCopy()))->toContain('s***@example.com')->not->toContain('secret.person');
})->with($sends);

it('masks a mail error in any mode, and any other error with APP_DEBUG off', function (Throwable $error, bool $debug): void {
    failingMailer($error);
    config(['app.debug' => $debug]);
    captureLog($log = new ArrayObject);

    Mail::to(SECRET_EMAIL)->queue(new CustomerAccountExistsMail);
    $failed = workUntilFailed();

    expect($failed[0])->toContain('s***@example.com')->not->toContain('secret.person')
        ->and(implode("\n", $log->getArrayCopy()))->not->toContain('secret.person');
})->with([
    'mail error, debug on' => [new TransportException('550 '.SECRET_EMAIL), true],
    'wrapped mail error' => [new RuntimeException('send failed', 0, new TransportException('550 '.SECRET_EMAIL)), false],
    'custom transport error' => [new RuntimeException('API refused '.SECRET_EMAIL), false],
]);

it('reports a direct send failure without the address (NF-15)', function (): void {
    config(['app.debug' => false]);
    captureLog($log = new ArrayObject);

    app(ExceptionHandler::class)->report(new TransportException('550 <'.SECRET_EMAIL.'> unknown'));

    expect(implode("\n", $log->getArrayCopy()))->toContain('s***@example.com')->not->toContain('secret.person');
});

it('masks an unusual recipient by its exact address', function (string $recipient, Closure $send): void {
    notif();
    failingMailer(new TransportException('550 5.1.1 <'.$recipient.'>: Recipient address rejected'));
    captureLog($log = new ArrayObject);

    $send($recipient);
    $text = workUntilFailed()[0].implode("\n", $log->getArrayCopy());

    // Symfony refuses some of the forms before the transport is reached: the parser then quotes them.
    expect($text)->toContain('@example.com')->not->toContain('ivan')->not->toContain('petrov');
})->with([
    'at sign inside quotes' => ['"ivan@petrov"@example.com'],
    'comment' => ['ivan(comment)petrov@example.com'],
    'comment with spaces' => ['ivan(a b)petrov@example.com'],
    'quoted with a space' => ['"ivan petrov"@example.com'],
])->with([
    'mailable' => [fn (string $to) => Mail::to($to)->queue(new CustomerAccountExistsMail)],
    'job' => [fn (string $to) => dispatch(new SendMailNotification(newOrder()->id, SendMailNotification::SHOP_NEW, $to))],
]);

it('replaces only mail errors in a web request and keeps the status (D-226)', function (): void {
    config(['app.debug' => false]);
    (new ReflectionProperty(Application::class, 'isRunningInConsole'))->setValue(app(), false);
    Route::get('/_probe-mail', fn () => throw new TransportException('550 <'.SECRET_EMAIL.'> unknown'));
    Route::get('/_probe-other', fn () => throw new LogicException('broke for '.SECRET_EMAIL));
    $reported = new ArrayObject;
    Event::listen(MessageLogged::class, fn (MessageLogged $event) => $reported[] = $event->context['exception'] ?? null);

    expect(app()->runningInConsole())->toBeFalse();
    $this->get('/_probe-mail')->assertStatus(500);
    $this->get('/_probe-other')->assertStatus(500);

    expect($reported[0])->toBeInstanceOf(MailDeliveryException::class)
        ->and($reported[0]->getMessage())->toContain('s***@example.com')->not->toContain('secret.person')
        ->and($reported[1])->toBeInstanceOf(LogicException::class);
});
