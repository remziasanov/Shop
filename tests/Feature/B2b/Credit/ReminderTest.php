<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Exceptions\SalesException;
use App\Jobs\SendCreditDigest;
use App\Jobs\SendCreditReminder;
use App\Mail\CreditReminderMail;
use App\Models\AdminAuditEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\B2b\Credit\CreditReminders;
use App\Services\B2b\Credit\CreditService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\CompanyMemberService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo('2027-03-01 05:20:00');
    creditOn(['credit_reminders' => true, 'credit_remind_before_days' => 3, 'credit_staff_digest' => true]);
    notif();
});

function creditDueOrder(string $due): Order
{
    $customer = makeCustomer();
    creditAccount($customer);
    $order = placeOnCredit($customer, sellable(['base_price' => '700.00']));
    $order->forceFill(['payment_due_at' => $due])->save();

    return $order;
}

it('reminds once before the due date and once on the day it is overdue (CR-06)', function (): void {
    $order = creditDueOrder('2027-03-05');
    Queue::fake();
    $reminders = app(CreditReminders::class);

    expect($reminders->remind())->toBe(0);
    $this->travelTo('2027-03-02 05:20:00');
    expect($reminders->remind())->toBe(1)->and($reminders->remind())->toBe(0);
    Queue::assertPushed(SendCreditReminder::class, fn ($job): bool => $job->kind === 'before' && $job->orderId === $order->id);

    // The due day itself is not overdue yet.
    $this->travelTo('2027-03-05 05:20:00');
    expect($reminders->remind())->toBe(0);
    $this->travelTo('2027-03-06 05:20:00');
    expect($reminders->remind())->toBe(1)->and($reminders->remind())->toBe(0);
    Queue::assertPushed(SendCreditReminder::class, fn ($job): bool => $job->kind === 'overdue');
    Queue::assertPushed(SendCreditReminder::class, 2);
});

it('sends nothing for a paid or cancelled order, or with the switch off', function (): void {
    $paid = creditDueOrder('2027-03-02');
    pay($paid, 700);
    Queue::fake();
    expect(app(CreditReminders::class)->remind())->toBe(0);

    creditDueOrder('2027-03-02');
    creditOn(['credit_reminders' => false]);
    expect(app(CreditReminders::class)->remind())->toBe(0);
    Queue::assertNotPushed(SendCreditReminder::class);
});

it('writes a letter with the amount and the date, and checks the state again when the job runs', function (): void {
    $order = creditDueOrder('2027-03-03');
    Mail::fake();
    $job = new SendCreditReminder($order->id, (int) $order->customer_id, 'before');
    app()->call([$job, 'handle']);
    Mail::assertSent(CreditReminderMail::class, fn (CreditReminderMail $mail): bool => str_contains($mail->body, '700') && str_contains($mail->body, '03.03.2027') && str_contains($mail->url, $order->uuid));

    Mail::fake();
    pay($order, 700);
    app()->call([$job, 'handle']);
    Mail::assertNothingSent();
});

it('reminds the author and the managers about an order of a company', function (): void {
    companiesOn();
    $owner = makeCustomer();
    $buyer = makeCustomer(['email' => 'buyer@example.com']);
    $company = companyOf($owner);
    addMember($company, $buyer);
    creditAccount($company);
    $buyer->forceFill(['active_company_id' => $company->id])->save();
    $order = placeOnCredit($buyer->refresh(), sellable(['base_price' => '700.00']));
    $order->forceFill(['payment_due_at' => '2027-03-02'])->save();
    Queue::fake();

    app(CreditReminders::class)->remind();
    Queue::assertPushed(SendCreditReminder::class, 2);
    Queue::assertPushed(SendCreditReminder::class, fn ($job): bool => $job->customerId === $owner->id);
    Queue::assertPushed(SendCreditReminder::class, fn ($job): bool => $job->customerId === $buyer->id);
});

it('sends the staff one digest a day without names (CR-06, NF-178)', function (): void {
    $first = creditDueOrder('2027-03-20');
    creditDueOrder('2027-02-25');
    $first->forceFill(['payment_due_at' => '2027-02-20'])->save();
    Queue::fake();

    expect(app(CreditReminders::class)->digest())->toBeGreaterThan(0)->and(app(CreditReminders::class)->digest())->toBe(0);
    Queue::assertPushed(SendCreditDigest::class, fn (SendCreditDigest $job): bool => preg_replace('/\s+/u', ' ', implode('|', $job->params)) === '2|1 400 ₽');
    $this->artisan('shop:b2b')->assertSuccessful();
});

it('moves the due date of one order only with the right and a reason (CR-05)', function (): void {
    $order = creditDueOrder('2027-03-02');
    $order->forceFill(['credit_overdue_notified_at' => now()])->save();
    $service = app(CreditService::class);

    expect(fn () => $service->moveDueDate($order->id, now()->addDays(10), 'x', User::factory()->manager()->create()))->toThrow(AuthorizationException::class);
    expect(fn () => $service->moveDueDate($order->id, now()->addDays(10), ' ', editAdmin()))->toThrow(SalesException::class);
    $service->moveDueDate($order->id, now()->addDays(10), 'Договорились', editAdmin());

    expect($order->refresh()->payment_due_at->toDateString())->toBe('2027-03-11')
        ->and($order->credit_overdue_notified_at)->toBeNull()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::CreditDueMoved->value)->count())->toBe(1);
});

it('does not tell a removed member about a company order (CR-06, CO-04)', function (): void {
    companiesOn();
    $owner = makeCustomer(['email' => 'owner@example.com']);
    $buyer = makeCustomer(['email' => 'buyer@example.com']);
    $company = companyOf($owner);
    $member = addMember($company, $buyer);
    creditAccount($company);
    $buyer->forceFill(['active_company_id' => $company->id])->save();
    $order = placeOnCredit($buyer->refresh(), sellable(['base_price' => '700.00']));
    $order->forceFill(['payment_due_at' => '2027-03-02'])->save();
    app(CompanyMemberService::class)->remove($owner->refresh(), $company->id, $member->id);
    Queue::fake();
    app(CreditReminders::class)->remind();
    $jobs = Queue::pushed(SendCreditReminder::class);
    Mail::fake();
    $jobs->each(fn (SendCreditReminder $job) => app()->call([$job, 'handle']));

    Mail::assertSent(CreditReminderMail::class, 1);
    Mail::assertSent(CreditReminderMail::class, fn (CreditReminderMail $mail): bool => $mail->hasTo('owner@example.com'));
});

it('reads the memberships again in a queue worker that already read them (CR-06, CO-04)', function (): void {
    companiesOn();
    $owner = makeCustomer(['email' => 'owner@example.com']);
    $buyer = makeCustomer(['email' => 'buyer@example.com']);
    $company = companyOf($owner);
    $member = addMember($company, $buyer);
    creditAccount($company);
    $buyer->forceFill(['active_company_id' => $company->id])->save();
    $order = placeOnCredit($buyer->refresh(), sellable(['base_price' => '700.00']));
    $order->forceFill(['payment_due_at' => '2027-03-02'])->save();
    // An earlier job of the same worker run read the membership; another process removes it.
    expect(app(CompanyAccess::class)->canSeeOrder($buyer, $order->refresh()))->toBeTrue();
    $member->delete();
    Mail::fake();

    app()->call([new SendCreditReminder($order->id, $buyer->id, 'before'), 'handle']);

    Mail::assertNothingSent();
});
