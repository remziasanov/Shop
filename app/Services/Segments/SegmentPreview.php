<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Jobs\CountSegmentPreview;
use App\Models\Customer;
use App\Models\User;
use App\Services\Users\PermissionService;
use App\Settings\ReengagementSettings;
use App\Support\AtomicRateLimiter;
use App\Support\PiiMask;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * «Посчитать» (SG-07): the count of the conditions of a form, at once for a small base and in the queue for a large one.
 * The result is cached under the staff member's id; names are resolved only for those who may see customers.
 */
final class SegmentPreview
{
    public const SYNC_LIMIT = 5000;

    public const SAMPLE = 5;

    public const TTL_MINUTES = 10;

    /** Counts of a large base one staff member may queue in a minute: the queue of the shop is shared. */
    public const QUEUED_PER_MINUTE = 6;

    public function __construct(
        private readonly SegmentQuery $query,
        private readonly SegmentReferences $references,
        private readonly SegmentService $segments,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @return string the key of the result
     *
     * @throws AuthorizationException
     */
    public function start(User $actor, SegmentConditions $conditions): string
    {
        $this->authorize($actor);
        $key = Str::random(32);

        $settings = app(ReengagementSettings::class);
        $settings->refresh();

        if ($conditions->usesStats() && $settings->stats_calculated_at === null) {
            $this->put($actor->id, $key, ['status' => 'no_stats']);
        } elseif ($this->references->broken($conditions)) {
            $this->put($actor->id, $key, ['status' => 'broken']);
        } elseif (Customer::query()->count() <= self::SYNC_LIMIT) {
            $this->count($actor->id, $key, $conditions);
        } elseif (AtomicRateLimiter::hit('segment-preview:'.$actor->id, 60) > self::QUEUED_PER_MINUTE) {
            $this->put($actor->id, $key, ['status' => 'throttled']);
        } else {
            $this->put($actor->id, $key, ['status' => 'pending']);
            CountSegmentPreview::dispatch($actor->id, $key, $conditions->items);
        }

        return $key;
    }

    public function count(int $userId, string $key, SegmentConditions $conditions): void
    {
        $query = $this->query->customers($conditions);

        $this->put($userId, $key, [
            'status' => 'done',
            'count' => (clone $query)->toBase()->count(),
            'sample' => $query->orderBy('customers.id')->limit(self::SAMPLE)->pluck('customers.id')->all(),
        ]);
    }

    /**
     * @return array{status: string, count?: int, sample?: list<array{name: string, email: string}>}
     *
     * @throws AuthorizationException
     */
    public function result(User $actor, string $key): array
    {
        $this->authorize($actor);
        $result = Cache::get($this->cacheKey($actor->id, $key));

        if (! is_array($result)) {
            return ['status' => 'expired'];
        }

        if ($result['status'] === 'done') {
            $result['sample'] = $this->permissions->allows($actor, 'customers.view')
                ? Customer::query()->whereKey($result['sample'])->orderBy('id')->get(['id', 'name', 'email'])
                    ->map(fn (Customer $customer): array => ['name' => $customer->name, 'email' => PiiMask::email($customer->email)])
                    ->all()
                : [];
        }

        return $result;
    }

    public function fail(int $userId, string $key): void
    {
        $this->put($userId, $key, ['status' => 'failed']);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function put(int $userId, string $key, array $result): void
    {
        Cache::put($this->cacheKey($userId, $key), $result, now()->addMinutes(self::TTL_MINUTES));
    }

    private function cacheKey(int $userId, string $key): string
    {
        return 'segment-preview:'.$userId.':'.$key;
    }

    private function authorize(User $actor): void
    {
        if (! $this->segments->allows($actor, 'segments.create') && ! $this->segments->allows($actor, 'segments.update')) {
            throw new AuthorizationException;
        }
    }
}
