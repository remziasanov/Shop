<?php

declare(strict_types=1);

it('writes the buttons of the cart notices on the deep warning colour, readable in every theme (AX-02)', function (): void {
    $view = (string) file_get_contents(resource_path('views/livewire/storefront/cart-page.blade.php'));

    expect(substr_count($view, 'bg-warn-deep px-4 py-2 text-sm font-medium text-on-solid'))->toBe(2)
        ->and($view)->not->toContain('bg-warn-solid');
});
