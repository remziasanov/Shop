<?php

declare(strict_types=1);

namespace App\Filament\Resources\Stocktakes\Support;

use App\Models\User;
use App\Services\Warehouse\StocktakeException;
use App\Services\Warehouse\StocktakeService;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * Turns a refusal of the service into a notification; a missing right is a 403.
 */
trait RunsStocktakeAction
{
    protected function service(): StocktakeService
    {
        return app(StocktakeService::class);
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T|null
     */
    protected function attempt(Closure $work): mixed
    {
        try {
            return $work();
        } catch (StocktakeException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return null;
        } catch (AuthorizationException) {
            abort(403);
        }
    }
}
