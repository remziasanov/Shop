<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\AuditAction;
use App\Enums\CategoryAccessMode;
use App\Exceptions\CustomerGroupException;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\PromoCodeBatch;
use App\Services\Catalog\CatalogVersion;
use App\Services\Pricing\PriceListBuilder;
use App\Services\Users\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Saves and deletes customer groups together with their category selection (CG-01, CG-05, CG-25). Saving moves the
 * catalog version on, so every cached access set, menu and home page of every group is rebuilt (CG-19).
 */
final class CustomerGroupService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes  fillable attributes of the group
     * @param  list<int>|null  $categoryIds  selected categories; null leaves the selection unchanged
     */
    public function save(CustomerGroup $group, array $attributes, ?array $categoryIds = null): CustomerGroup
    {
        DB::transaction(function () use ($group, $attributes, $categoryIds): void {
            $created = ! $group->exists;
            $group->fill($attributes)->save();
            $fields = array_keys($group->getChanges());
            $categoriesChanged = false;

            if ($categoryIds !== null) {
                // The «all» mode keeps no selection, whatever was left in the form.
                $ids = $group->category_access_mode === CategoryAccessMode::All ? [] : array_values(array_unique($categoryIds));
                $categoriesChanged = array_filter($group->categories()->sync($ids)) !== [];
            }

            // CG-19 / RB-12: the journal keeps ids and field names only.
            if ($created) {
                $this->audit->record(AuditAction::CustomerGroupCreated, null, $group, ['code' => $group->code]);
            } elseif ($fields !== [] || $categoriesChanged) {
                $this->audit->record(AuditAction::CustomerGroupUpdated, null, $group, ['fields' => array_values(array_diff($fields, ['updated_at'])), 'categories_changed' => $categoriesChanged]);
            }
        });

        // The selection changes after the model events: bump again so no access set of the old selection survives.
        CatalogVersion::bump();

        return $group;
    }

    /**
     * Makes the group the one new customers get (CG-11): the flag moves, there is exactly one such group.
     *
     * @throws CustomerGroupException the group is inactive
     */
    public function setDefaultForNew(CustomerGroup $group): void
    {
        if (! $group->is_active) {
            throw new CustomerGroupException(__('customer_groups.errors.inactive_default'));
        }

        DB::transaction(function () use ($group): void {
            CustomerGroup::query()->where('is_default_for_new', true)->where('id', '!=', $group->id)->update(['is_default_for_new' => false]);
            CustomerGroup::query()->whereKey($group->id)->update(['is_default_for_new' => true]);
            $this->audit->record(AuditAction::CustomerGroupDefaultChanged, null, $group);
        });

        $group->refresh();
        CatalogVersion::bump();
    }

    /**
     * Deletes a group (CG-25). Its customers move to `$moveCustomersTo` («Розница» by default); the group that new
     * customers get cannot be deleted before another one is chosen.
     *
     * @throws CustomerGroupException for the system groups «Гость» and «Розница» and for the default group of new customers
     */
    public function delete(CustomerGroup $group, ?CustomerGroup $moveCustomersTo = null): void
    {
        if ($group->is_system) {
            throw new CustomerGroupException(__('customer_groups.errors.system_group'));
        }

        if ($group->is_default_for_new) {
            throw new CustomerGroupException(__('customer_groups.errors.default_group'));
        }

        $target = $moveCustomersTo ?? CustomerGroup::retail();

        if ($target->id === $group->id || $target->isGuest() || ! $target->is_active) {
            throw new CustomerGroupException(__('customer_groups.errors.target_invalid'));
        }

        DB::transaction(function () use ($group, $target): void {
            $moved = Customer::query()->where('customer_group_id', $group->id)->update(['customer_group_id' => $target->id]);
            // Order snapshots keep `customer_group_name`; the id (no foreign key) must not point at a deleted group.
            Order::query()->where('customer_group_id', $group->id)->update(['customer_group_id' => null]);
            $this->stripFromBatchTemplates($group->id);
            $group->delete();
            $priceList = app(PriceListBuilder::class)->path($group);
            // The built price list of the group must not outlive it: an id can be reused on MySQL 5.7 after a restart.
            DB::afterCommit(fn () => Storage::disk(PriceListBuilder::DISK)->delete($priceList));
            $this->audit->record(AuditAction::CustomerGroupDeleted, null, $group, ['code' => $group->code, 'moved_to' => $target->id, 'customers_moved' => $moved]);
        });

        CatalogVersion::bump();
    }

    /**
     * Removes the group id from `promo_code_batches.template.group_ids` (a JSON column without a foreign key). Done in
     * PHP in chunks: JSON SQL functions differ between MySQL 5.7 and SQLite.
     */
    private function stripFromBatchTemplates(int $groupId): void
    {
        PromoCodeBatch::query()->whereNotNull('template')->chunkById(200, function ($batches) use ($groupId): void {
            foreach ($batches as $batch) {
                $template = $batch->template ?? [];
                $ids = $template['group_ids'] ?? null;

                if (! is_array($ids) || ! in_array($groupId, array_map('intval', $ids), true)) {
                    continue;
                }

                $template['group_ids'] = array_values(array_filter(array_map('intval', $ids), fn (int $id): bool => $id !== $groupId));
                $batch->template = $template;
                // updated_at drives the stuck-batch resume check (TD-19): cleaning a template is not batch activity.
                PromoCodeBatch::withoutTimestamps(fn (): bool => $batch->save());
            }
        });
    }
}
