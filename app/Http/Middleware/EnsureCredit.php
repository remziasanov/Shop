<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\B2b\Credit\CreditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** CR-01: the page of deferred payment answers like an unknown address while the function is off. */
class EnsureCredit
{
    public function __construct(private readonly CreditService $credit) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->credit->enabled(), 404);

        return $next($request);
    }
}
