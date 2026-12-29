<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Cart\QuickOrderAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QO-01: the quick order is a 404 while it is off and for a viewer without access.
 */
class EnsureQuickOrder
{
    public function __construct(private readonly QuickOrderAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->access->allowed(), 404);

        return $next($request);
    }
}
