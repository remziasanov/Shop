<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\OrderReturn;
use App\Services\Warehouse\WarehousePdfRenderer;
use App\Support\AtomicRateLimiter;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * RT-22: «Заявление на возврат товара» for a staff member with `returns.view`, at most 10 a minute (NF-111). Nothing is
 * stored and the answer is not cached. With returns off the route answers 404.
 */
final class ReturnStatementController
{
    private const PER_MINUTE = 10;

    public function __invoke(OrderReturn $return, WarehousePdfRenderer $renderer): Response
    {
        Gate::authorize('view', $return);

        abort_if(AtomicRateLimiter::hit('warehouse-pdf:'.auth()->id(), 60) > self::PER_MINUTE, 429);

        return response($renderer->returnStatement($return), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="return-'.$return->id.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
