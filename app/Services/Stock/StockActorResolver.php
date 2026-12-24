<?php

declare(strict_types=1);

namespace App\Services\Stock;

use Illuminate\Support\Facades\Auth;

/**
 * The staff member signed in to the admin panel, for journal rows whose caller named nobody (SJ-05). Null in the
 * console and in queue jobs; jobs pass their user explicitly.
 */
final class StockActorResolver
{
    public function userId(): ?int
    {
        $id = Auth::guard('web')->id();

        return $id === null ? null : (int) $id;
    }
}
