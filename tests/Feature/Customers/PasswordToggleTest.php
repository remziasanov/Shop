<?php

declare(strict_types=1);

/*
 * «Показать пароль» on every password field of the cabinet (NF-31 accessibility): the server renders a real password
 * field, Alpine only switches its type; without JavaScript the button stays hidden (x-cloak).
 */

beforeEach(function (): void {
    $this->withoutVite();
});

function passwordToggles(string $html): int
{
    return substr_count($html, 'data-password-toggle');
}

it('adds a show/hide button to the password field of the sign-in page (CA-06)', function (): void {
    $html = $this->get(route('customer.login'))->assertOk()->getContent();

    expect(passwordToggles($html))->toBe(1)
        ->and($html)->toContain('id="lg-password" name="password" type="password"')
        ->toContain('aria-controls="lg-password"')
        ->toContain(__('account.fields.show_password'))
        ->toContain(__('account.fields.hide_password'))
        ->toMatch('/<button type="button" x-cloak[^>]*data-password-toggle/');
});

it('adds the button to both password fields of the registration page (CA-02)', function (): void {
    $html = $this->get(route('customer.register'))->assertOk()->getContent();

    expect(passwordToggles($html))->toBe(2)
        ->and(substr_count($html, 'type="password" x-bind:type="shown ? \'text\' : \'password\'"'))->toBe(2);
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
        ->and(substr_count($page, 'data-password-toggle'))->toBe(1);
});
