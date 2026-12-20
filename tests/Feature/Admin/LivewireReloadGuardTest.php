<?php

declare(strict_types=1);

use App\Models\User;

/**
 * D-212: the guard that reloads a tab once when a Livewire update answers 404 after a deploy is on the admin panel and
 * on the storefront (the same partial).
 */
it('puts the reload guard on the admin panel', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/'.config('shop.admin_path'))
        ->assertOk()
        ->assertSee('shop:lw-reload:', false)
        ->assertSee('interceptRequest', false);
});

it('puts the reload guard on the storefront', function (): void {
    $this->withoutVite();

    $this->get('/')->assertOk()->assertSee('shop:lw-reload:', false)->assertSee('sessionStorage', false);
});
