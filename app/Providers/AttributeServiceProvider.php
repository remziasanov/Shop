<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Product;
use App\Services\Catalog\AttributeMigrationState;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Wiring of the characteristics migration state (FL-04): one {@see AttributeMigrationState} per request, so its
 * «is something still JSON-only» scan runs once per render (the product list asks 4 times).
 */
class AttributeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a long-lived process (queue worker, tests keep the container) starts every job/request without the memo.
        $this->app->scoped(AttributeMigrationState::class);
    }

    public function boot(): void
    {
        // A product written during the request (import legacy branch, editor, factory) can create or fix a
        // JSON-only product: the memoized answer is dropped. Raw `DB::table()` writers call forgetPending() themselves.
        $forget = function (): void {
            if ($this->app->resolved(AttributeMigrationState::class)) {
                $this->app->make(AttributeMigrationState::class)->forgetPending();
            }
        };

        foreach (['saved', 'deleted', 'restored', 'forceDeleted'] as $event) {
            Event::listen("eloquent.{$event}: ".Product::class, $forget);
        }
    }
}
