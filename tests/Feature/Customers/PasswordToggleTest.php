<?php

declare(strict_types=1);

use App\Enums\VerificationPurpose;
use Illuminate\Support\Facades\Mail;

/*
 * «Показать пароль» on every password field of the cabinet (NF-31 accessibility): the server renders a real password
 * field, Alpine only switches its type; without JavaScript the button stays hidden (x-cloak).
 */

beforeEach(function (): void {
    $this->withoutVite();
    Mail::fake();
});

function passwordToggles(string $html): int
{
    return substr_count($html, 'data-password-toggle');
}

/** The opening tag of the input with this id. */
function inputTag(string $html, string $id): string
{
    preg_match('/<input id="'.preg_quote($id, '/').'"[^>]*>/', $html, $match);

    return $match[0] ?? '';
}

it('adds a show/hide button to the password field of the sign-in page (CA-06)', function (): void {
    $html = $this->get(route('customer.login'))->assertOk()->getContent();
    $input = inputTag($html, 'lg-password');

    expect(passwordToggles($html))->toBe(1)
        ->and($input)->toContain('name="password" type="password"')
        ->toContain('autocomplete="current-password"')
        ->not->toContain('value=')
        ->and($html)->toContain('aria-controls="lg-password"')
        ->toContain(__('account.fields.show_password'))
        ->toContain(__('account.fields.hide_password'))
        // The label says what a click does; aria-pressed would contradict it («Скрыть пароль, нажата»).
        ->not->toContain('aria-pressed')
        ->toMatch('/<button type="button" x-cloak[^>]*data-password-toggle/')
        // On submit the field goes back to a password for password managers and autofill.
        ->toContain("\$refs.input.type = 'password'");
});

it('adds the button to both password fields of the registration page and keeps the error state (CA-02)', function (): void {
    $html = $this->get(route('customer.register'))->assertOk()->getContent();

    expect(passwordToggles($html))->toBe(2)
        ->and(substr_count($html, 'type="password" x-ref="input" x-bind:type="shown ? \'text\' : \'password\'"'))->toBe(2)
        ->and(inputTag($html, 'rg-password'))->toContain('autocomplete="new-password"');

    $this->from(route('customer.register'))
        ->post(route('customer.register.store'), registrationBody(['password' => 'short', 'password_confirmation' => 'short']))
        ->assertRedirect(route('customer.register'));

    $input = inputTag($this->get(route('customer.register'))->getContent(), 'rg-password');

    expect($input)->toContain('aria-invalid="true"')
        ->toContain('aria-describedby="')
        ->toContain('rg-password-error')
        ->not->toContain('value=');
});

it('adds the button to the new password fields of the reset page (CA-07)', function (): void {
    makeCustomer(['email' => 'toggle.reset@example.com']);
    $this->post(route('customer.password.send-code'), ['email' => 'toggle.reset@example.com'])->assertRedirect(route('customer.password.code'));
    $this->post(route('customer.password.verify'), ['code' => lastSentCode(VerificationPurpose::PasswordReset)])
        ->assertRedirect(route('customer.password.reset'));

    $html = $this->get(route('customer.password.reset'))->assertOk()->getContent();

    expect(passwordToggles($html))->toBe(2)
        ->and(inputTag($html, 'rs-password'))->toContain('type="password"')->toContain('autocomplete="new-password"');
});

it('adds the button to the password fields of the profile (CA-08)', function (): void {
    signInCustomer($this, makeCustomer());

    $html = $this->get(route('customer.profile'))->assertOk()->getContent();

    // Every password field of the page (current, new, confirmation…) gets its own button.
    expect(passwordToggles($html))->toBe(substr_count($html, 'type="password"'))
        ->and(passwordToggles($html))->toBeGreaterThan(1);
});

it('keeps other fields without the button and never echoes a password back', function (): void {
    $this->from(route('customer.login'))
        ->post(route('customer.login.store'), ['email' => 'nobody@example.com', 'password' => 'secret-typed-1'])
        ->assertRedirect(route('customer.login'));

    $page = $this->get(route('customer.login'))->getContent();

    expect($page)->not->toContain('secret-typed-1')
        ->and(substr_count($page, 'data-password-toggle'))->toBe(1)
        ->and(inputTag($page, 'lg-email'))->toContain('type="email"')->not->toContain('x-bind:type');
});
