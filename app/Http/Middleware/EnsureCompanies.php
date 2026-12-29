<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Customers\Companies\CompanyAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** CO-01: the pages of companies answer like unknown addresses while the function is off. */
class EnsureCompanies
{
    public function __construct(private readonly CompanyAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->access->enabled(), 404);

        return $next($request);
    }
}
