<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

use App\Enums\CarrierCode;
use App\Models\User;
use App\Services\Users\PermissionService;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * DL-10: five failures of a service in a row stop the storefront requests to it for ten minutes, then one trial request
 * is let through. Staff with `settings.delivery.update` are told at most once a day per service.
 */
final class CarrierBreaker
{
    public const THRESHOLD = 5;

    public const OPEN_SECONDS = 600;

    public const HINT_THRESHOLD = 3;

    public const HINT_SECONDS = 300;

    /** Seconds a failed hint waits for the counter; `shop.hint_lock_wait` overrides it (tests). */
    public const HINT_LOCK_WAIT = 2;

    public function __construct(private readonly PermissionService $permissions) {}

    /** Whether a storefront request may go; after the pause only the first caller gets the trial. */
    public function allows(CarrierCode $code): bool
    {
        $until = $this->openUntil($code);

        if ($until === null) {
            return Cache::get($this->key($code, 'until')) === null || Cache::add($this->key($code, 'probe'), 1, 30);
        }

        return false;
    }

    /** The end of the current pause; null when the service is not paused. */
    public function openUntil(CarrierCode $code): ?CarbonImmutable
    {
        $until = Cache::get($this->key($code, 'until'));

        return is_int($until) && $until > now()->getTimestamp() ? CarbonImmutable::createFromTimestamp($until, config('app.timezone')) : null;
    }

    /** True once per pause: the journal gets one row for it, not one per page render. */
    public function claimJournal(CarrierCode $code): bool
    {
        return Cache::add($this->key($code, 'journaled:'.(int) Cache::get($this->key($code, 'until'), 0)), 1, self::OPEN_SECONDS);
    }

    public function success(CarrierCode $code): void
    {
        foreach (['count', 'until', 'probe'] as $name) {
            Cache::forget($this->key($code, $name));
        }
    }

    public function failure(CarrierCode $code): void
    {
        try {
            $opened = Cache::lock($this->key($code, 'lock'), 5)->block(2, function () use ($code): bool {
                $count = (int) Cache::get($this->key($code, 'count'), 0) + 1;
                Cache::put($this->key($code, 'count'), $count, 3600);

                if ($count < self::THRESHOLD) {
                    return false;
                }

                Cache::put($this->key($code, 'until'), now()->getTimestamp() + self::OPEN_SECONDS, 86400);
                Cache::forget($this->key($code, 'probe'));

                return true;
            });
        } catch (LockTimeoutException) {
            return;
        }

        if ($opened) {
            $this->notifyStaff($code);
        }
    }

    /** AH-05: three failures in a row stop the address hints for five minutes. */
    public function hintsPaused(): bool
    {
        return Cache::has('delivery:breaker:hints:until');
    }

    public function hintsFailed(): void
    {
        // Under a lock: on the file cache `increment` is a read and a write, so parallel failures would be lost.
        try {
            Cache::lock('delivery:breaker:hints:lock', 5)->block((int) config('shop.hint_lock_wait', self::HINT_LOCK_WAIT), function (): void {
                Cache::add('delivery:breaker:hints:count', 0, 3600);

                if ((int) Cache::increment('delivery:breaker:hints:count') >= self::HINT_THRESHOLD) {
                    Cache::put('delivery:breaker:hints:until', 1, self::HINT_SECONDS);
                    Cache::forget('delivery:breaker:hints:count');
                }
            });
        } catch (LockTimeoutException) {
            return;
        }
    }

    public function hintsSucceeded(): void
    {
        Cache::forget('delivery:breaker:hints:count');
    }

    private function notifyStaff(CarrierCode $code): void
    {
        if (! Cache::add('delivery:alert:'.$code->value, 1, 86400)) {
            return;
        }

        try {
            $staff = User::query()->where('is_active', true)->limit(200)->get()
                ->filter(fn (User $user): bool => $this->permissions->allows($user, 'settings.delivery.update'));

            if ($staff->isNotEmpty()) {
                Notification::make()->warning()
                    ->title(__('delivery.breaker.title', ['carrier' => $code->label()]))
                    ->sendToDatabase($staff);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function key(CarrierCode $code, string $name): string
    {
        return 'delivery:breaker:'.$code->value.':'.$name;
    }
}
