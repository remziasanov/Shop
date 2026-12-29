<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Exceptions\CompanyException;
use App\Jobs\SendCompanyInvitation;
use App\Mail\CompanyInvitationMail;
use App\Models\CompanyMember;
use App\Services\Customers\Companies\CompanyInvitationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * CO-07: invitations. The queue of the tests runs jobs at once, so a sent invitation is in the fake mail.
 */

beforeEach(function (): void {
    $this->withoutVite();
    Cache::flush();
    Mail::fake();
    companiesOn();
    $this->owner = makeCustomer(['email' => 'anna@example.com']);
    $this->company = companyOf($this->owner, ['name' => 'best-shop.example']);
    signInCustomer($this, $this->owner);
});

/** Invites and returns the token of the letter. */
function inviteMember(object $test, string $email, string $role = 'buyer'): string
{
    signInCustomer($test, $test->owner);
    nextRequest();
    $test->post(route('customer.companies.invite', $test->company->id), ['email' => $email, 'role' => $role])->assertSessionDoesntHaveErrors();

    $mail = Mail::sent(CompanyInvitationMail::class)->last();
    preg_match('#company-invitations/([A-Za-z0-9]+)#', $mail->acceptUrl, $found);

    return $found[1];
}

it('stores the hash only, sends a fixed letter and never links the company name (CO-07, NF-177)', function (): void {
    $token = inviteMember($this, 'BORIS@Example.com');
    $member = CompanyMember::query()->where('status', CompanyMemberStatus::Invited->value)->firstOrFail();

    expect($member->invited_email)->toBe('boris@example.com')
        ->and($member->invite_token_hash)->toBe(hash('sha256', $token))
        ->and($member->getRawOriginal('invite_token_hash'))->not->toContain($token)
        ->and($member->invite_expires_at->toDateString())->toBe(now()->addDays(7)->toDateString());

    $mail = Mail::sent(CompanyInvitationMail::class)->last();
    $html = $mail->render();
    expect($html)->not->toContain('best-shop.example')->toContain("best-shop\u{2060}.\u{2060}example")
        ->and(CompanyInvitationMail::defang('http://a.ru x@y.ru'))->toBe("http:\u{2060}//a\u{2060}.\u{2060}ru x\u{2060}@\u{2060}y\u{2060}.\u{2060}ru")
        ->and(mb_strlen(str_replace("\u{2060}", '', CompanyInvitationMail::defang(str_repeat('а', 90)))))->toBe(60);
});

it('queues the invitation with the row id only (NF-177)', function (): void {
    Queue::fake();
    $this->post(route('customer.companies.invite', $this->company->id), ['email' => 'b@example.com', 'role' => 'buyer'])->assertSessionDoesntHaveErrors();

    Queue::assertPushed(SendCompanyInvitation::class, fn (SendCompanyInvitation $job): bool => ! str_contains(serialize($job), 'b@example.com'));
});

it('accepts only the signed-in owner of the confirmed address, once (CO-07)', function (): void {
    $token = inviteMember($this, 'boris@example.com');
    $other = makeCustomer(['email' => 'viktor@example.com']);
    // The accent collation of MySQL would treat it as the same address (D-392); the comparison in PHP does not.
    $accented = makeCustomer(['email' => 'bóris@example.com']);
    $url = route('customer.company.invitation', $token);

    nextRequest();
    signInCustomer($this, $other);
    $this->get($url)->assertOk()->assertSee('data-invitation', false);
    $this->post($url)->assertSessionHasErrors('invitation');

    nextRequest();
    signInCustomer($this, $accented);
    $this->post($url);
    expect(memberOf($this->company, $accented))->toBeNull();
    $accented->delete();

    $unconfirmed = makeCustomer(['email' => 'boris@example.com', 'email_verified_at' => null]);
    nextRequest();
    signInCustomer($this, $unconfirmed);
    $this->post($url);
    expect(memberOf($this->company, $unconfirmed))->toBeNull();

    $unconfirmed->forceFill(['email_verified_at' => now()])->save();
    nextRequest();
    signInCustomer($this, $unconfirmed);
    $this->post($url)->assertRedirect(route('customer.company'))->assertSessionDoesntHaveErrors();

    expect(memberOf($this->company, $unconfirmed))->role->toBe(CompanyRole::Buyer)->status->toBe(CompanyMemberStatus::Active)->invite_token_hash->toBeNull()
        ->and($unconfirmed->refresh()->in_companies)->toBeTrue()
        ->and($this->owner->refresh()->in_companies)->toBeTrue();

    nextRequest();
    $this->post($url)->assertSessionHasErrors('invitation');
    expect(CompanyMember::query()->count())->toBe(2);
});

it('brings a guest back after signing in and refuses an expired link (CO-07)', function (): void {
    $token = inviteMember($this, 'new@example.com');
    $url = route('customer.company.invitation', $token);
    nextRequest();
    $this->flushSession();

    $this->get($url)->assertOk()->assertSee(route('customer.register'))->assertSessionHas('url.intended', $url);
    $this->post($url)->assertRedirect($url);

    $this->travel(8)->days();
    $this->get($url)->assertOk()->assertSee('data-invitation-invalid', false);
    expect(app(CompanyInvitationService::class)->find($token))->toBeNull();
});

it('refuses an inviter whose address is not confirmed', function (): void {
    $this->owner->forceFill(['email_verified_at' => null])->save();
    expect(fn () => app(CompanyInvitationService::class)->invite($this->owner->refresh(), $this->company->id, 'b@example.com', CompanyRole::Buyer))
        ->toThrow(CompanyException::class, 'после подтверждения вашего e-mail');
    $this->post(route('customer.companies.invite', $this->company->id), ['email' => 'b@example.com', 'role' => 'buyer']);

    expect(CompanyMember::query()->where('status', CompanyMemberStatus::Invited->value)->count())->toBe(0);
    Mail::assertNothingSent();
});

it('limits invitations of one customer, of the shop and of one address (CO-07)', function (): void {
    companiesOn(['company_members_max' => 100]);

    foreach (range(1, 10) as $i) {
        inviteMember($this, "p{$i}@example.com");
    }

    $this->post(route('customer.companies.invite', $this->company->id), ['email' => 'p11@example.com', 'role' => 'buyer'])->assertSessionHasErrors('email');
    Mail::assertSentTimes(CompanyInvitationMail::class, 10);

    // The whole shop.
    Cache::flush();
    companiesOn(['company_invites_per_day' => 1]);
    inviteMember($this, 'q1@example.com');
    $this->post(route('customer.companies.invite', $this->company->id), ['email' => 'q2@example.com', 'role' => 'buyer'])->assertSessionHasErrors('email');

    // Three unanswered for one address, from three companies.
    Cache::flush();
    companiesOn(['company_invites_per_day' => 100, 'companies_per_customer' => 10]);

    foreach (range(1, 3) as $i) {
        $this->company = companyOf($this->owner, ['name' => "ООО {$i}"]);
        inviteMember($this, 'target@example.com');
    }

    $this->company = companyOf($this->owner);
    signInCustomer($this, $this->owner);
    $this->post(route('customer.companies.invite', $this->company->id), ['email' => 'target@example.com', 'role' => 'buyer'])->assertSessionHasErrors('email');
});

it('limits the members of a company and keeps one invitation per address (CO-02)', function (): void {
    companiesOn(['company_members_max' => 2]);
    inviteMember($this, 'a@example.com');
    $token = inviteMember($this, 'a@example.com', 'viewer');

    expect(CompanyMember::query()->where('invited_email', 'a@example.com')->count())->toBe(1);
    $this->post(route('customer.companies.invite', $this->company->id), ['email' => 'b@example.com', 'role' => 'buyer'])->assertSessionHasErrors();
    expect(app(CompanyInvitationService::class)->find($token)?->role)->toBe(CompanyRole::Viewer);
});

it('waits for the shop when approval is on (CO-07)', function (): void {
    companiesOn(['company_invites_need_approval' => true]);
    $token = inviteMember($this, 'boris@example.com');
    $boris = makeCustomer(['email' => 'boris@example.com']);
    signInCustomer($this, $boris);
    nextRequest();
    $this->post(route('customer.company.invitation', $token))->assertSessionDoesntHaveErrors();

    expect(memberOf($this->company, $boris)->status)->toBe(CompanyMemberStatus::PendingApproval)
        ->and($boris->refresh()->in_companies)->toBeFalse();
    nextRequest();
    $this->get(route('customer.company'))->assertSee('data-pending-companies', false);
});
