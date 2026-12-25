<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Enums\AuditAction;
use App\Enums\SegmentBuildStart;
use App\Enums\SegmentConditionType;
use App\Exceptions\SegmentException;
use App\Jobs\RecalculateCustomerStats;
use App\Models\CustomerSegment;
use App\Models\User;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * What staff do with segments (SG-02, SG-06, SG-12, SG-13). The switch and the rights are checked here, whatever the
 * pages show.
 */
final class SegmentService
{
    public const MAX_SEGMENTS = 50;

    public const NAME_LENGTH = 100;

    public const DESCRIPTION_LENGTH = 500;

    public function __construct(
        private readonly SegmentBuilder $builder,
        private readonly SegmentReferences $references,
        private readonly SegmentUsage $usage,
        private readonly MarketingFeatures $features,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function allows(User $actor, string $permission): bool
    {
        return $this->features->segments() && $this->permissions->allows($actor, $permission);
    }

    /**
     * @param  array{name?: mixed, description?: mixed, is_active?: mixed, conditions?: mixed}  $data
     *
     * @throws SegmentException|AuthorizationException
     */
    public function save(User $actor, ?CustomerSegment $segment, array $data): CustomerSegment
    {
        $creating = $segment === null;
        $this->authorize($actor, $creating ? 'segments.create' : 'segments.update');

        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($name === '' || mb_strlen($name) > self::NAME_LENGTH || mb_strlen($description) > self::DESCRIPTION_LENGTH) {
            throw new SegmentException(__('segments.errors.name'));
        }

        $conditions = SegmentConditions::fromArray($data['conditions'] ?? null);
        $this->references->forget();

        if ($this->references->broken($conditions)) {
            throw new SegmentException(__('segments.errors.missing_reference'));
        }

        $changed = $creating || $segment->conditions != $conditions->items;

        $segment = DB::transaction(function () use ($actor, $segment, $creating, $name, $description, $data, $conditions): CustomerSegment {
            if ($creating) {
                // The lock of one row keeps two parallel creations within the limit.
                if (CustomerSegment::query()->lockForUpdate()->count() >= self::MAX_SEGMENTS) {
                    throw new SegmentException(__('segments.errors.too_many_segments', ['max' => self::MAX_SEGMENTS]));
                }

                $segment = new CustomerSegment(['created_by' => $actor->id]);
            }

            if (CustomerSegment::query()->where('name', $name)->when($segment->exists, fn ($query) => $query->whereKeyNot($segment->id))->exists()) {
                throw new SegmentException(__('segments.errors.name_taken'));
            }

            $segment->fill([
                'name' => $name,
                'description' => $description === '' ? null : $description,
                'conditions' => $conditions->items,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'updated_by' => $actor->id,
            ])->save();

            $this->audit->record($creating ? AuditAction::SegmentCreated : AuditAction::SegmentUpdated, $actor, $segment, $this->auditData($segment));

            return $segment;
        });

        if ($changed) {
            $this->builder->start($segment);
        }

        return $segment->refresh();
    }

    /**
     * @throws SegmentException the segment is used
     * @throws AuthorizationException
     */
    public function delete(User $actor, CustomerSegment $segment): void
    {
        $this->authorize($actor, 'segments.delete');

        DB::transaction(function () use ($actor, $segment): void {
            $locked = CustomerSegment::query()->whereKey($segment->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $uses = $this->usage->of($locked);

            if ($uses !== []) {
                throw new SegmentException(__('segments.errors.in_use', ['uses' => implode('; ', $uses)]));
            }

            $data = $this->auditData($locked);
            $locked->delete();
            $this->audit->record(AuditAction::SegmentDeleted, $actor, $locked, $data);
        });
    }

    public function rebuild(User $actor, CustomerSegment $segment): SegmentBuildStart
    {
        $this->authorize($actor, 'segments.update');

        return $this->builder->start($segment);
    }

    /**
     * «Пересчитать показатели всех покупателей» (SG-06).
     */
    public function recalculateStats(User $actor): void
    {
        $this->authorize($actor, 'segments.update');

        RecalculateCustomerStats::dispatch(true);
    }

    /**
     * SG-12: the ready-made segments whose names are still free.
     *
     * @return int segments created
     */
    public function addPresets(User $actor): int
    {
        $this->authorize($actor, 'segments.create');
        $created = 0;

        foreach (self::presets() as $key => $conditions) {
            $name = __('segments.presets.'.$key);

            if (CustomerSegment::query()->where('name', $name)->exists()) {
                continue;
            }

            if (CustomerSegment::query()->count() >= self::MAX_SEGMENTS) {
                break;
            }

            $this->save($actor, null, ['name' => $name, 'conditions' => $conditions]);
            $created++;
        }

        return $created;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public static function presets(): array
    {
        return [
            'new_without_orders' => [
                ['type' => SegmentConditionType::Registered->value, 'mode' => 'within', 'days' => 30],
                ['type' => SegmentConditionType::OrdersCount->value, 'from' => 0, 'to' => 0],
            ],
            'one_order' => [['type' => SegmentConditionType::OrdersCount->value, 'from' => 1, 'to' => 1]],
            'regular' => [['type' => SegmentConditionType::OrdersCount->value, 'from' => 3]],
            'lapsed' => [['type' => SegmentConditionType::LastOrder->value, 'mode' => 'before', 'days' => 90]],
            'big_spenders' => [['type' => SegmentConditionType::OrdersTotal->value, 'from' => 3_000_000]],
            'telegram' => [['type' => SegmentConditionType::HasTelegram->value, 'value' => true]],
        ];
    }

    /**
     * @return array{name: string, members: int|null}
     */
    private function auditData(CustomerSegment $segment): array
    {
        return ['name' => $segment->name, 'members' => $segment->members_count];
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }
}
