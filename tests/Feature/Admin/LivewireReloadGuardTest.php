<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Js;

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

it('guards against a reload loop with a flag cleared only by a successful update (D-212)', function (): void {
    $this->withoutVite();

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)
        ->toContain('ctx.onSuccess')
        ->toContain('sessionStorage.removeItem(key)')
        ->toContain('sessionStorage.getItem(key) !== null')
        ->toContain('startedAfterReload = window.sessionStorage.getItem(key) !== null')
        ->toContain('|| startedAfterReload')
        ->not->toContain('WINDOW_MS')
        ->toContain('window.confirm(dirtyMessage)')
        ->toContain((string) Js::from(__('shop.reload_guard.dirty_confirm')));
});
