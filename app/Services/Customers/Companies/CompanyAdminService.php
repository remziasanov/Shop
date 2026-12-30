<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\AuditAction;
use App\Exceptions\CompanyException;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\CustomerGroup;
use App\Models\User;
use App\Services\Users\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * CO-09: what staff do with a company itself: requisites, block with a reason, pinned group. Each action needs
 * `companies.update` and writes the journal (ids and names of fields only).
 */
final class CompanyAdminService
{
    public function __construct(private readonly CompanyGuard $guard, private readonly CompanyAccess $access, private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, inn: string, kpp?: string|null, ogrn?: string|null, legal_address: string}  $data
     */
    public function updateRequisites(User $actor, int $companyId, array $data): void
    {
        $this->change($actor, $companyId, AuditAction::CompanyUpdated, function (CustomerCompany $company) use ($data): void {
            $blank = fn (?string $value): ?string => trim((string) $value) === '' ? null : trim((string) $value);
            $company->fill([
                'name' => trim($data['name']),
                'inn' => (string) preg_replace('/\s+/', '', $data['inn']),
                'kpp' => $blank($data['kpp'] ?? null),
                'ogrn' => $blank($data['ogrn'] ?? null),
                'legal_address' => trim($data['legal_address']),
            ]);
        });
    }

    public function block(User $actor, int $companyId, ?string $reason): void
    {
        $this->change($actor, $companyId, AuditAction::CompanyBlocked, function (CustomerCompany $company) use ($reason): void {
            $company->forceFill(['is_blocked' => true, 'blocked_reason' => trim((string) $reason) === '' ? null : trim((string) $reason)]);
        });
    }

    public function unblock(User $actor, int $companyId): void
    {
        $this->change($actor, $companyId, AuditAction::CompanyUnblocked, function (CustomerCompany $company): void {
            $company->forceFill(['is_blocked' => false, 'blocked_reason' => null]);
        });
    }

    /**
     * CO-03, CO-09: back from the archive. A company without a manager (closed by the erasure of an account) stays there.
     *
     * @throws CompanyException
     */
    public function restore(User $actor, int $companyId): void
    {
        $this->change($actor, $companyId, AuditAction::CompanyUpdated, function (CustomerCompany $company): void {
            if ($company->archived_at === null) {
                return;
            }

            if ($company->customer_id === null) {
                throw new CompanyException(__('b2b.companies.errors.no_manager'));
            }

            // CO-02: the limit of companies of the main manager, under the lock of their row.
            Customer::query()->whereKey($company->customer_id)->lockForUpdate()->first();
            $this->guard->assertRoomForCompany($company->customer_id);
            $company->forceFill(['archived_at' => null]);
        });
    }

    /** CO-06: a pinned group does not depend on the main manager. */
    public function pinGroup(User $actor, int $companyId, ?int $groupId): void
    {
        $this->change($actor, $companyId, AuditAction::CompanyUpdated, function (CustomerCompany $company) use ($groupId): void {
            $group = $groupId === null ? null : CustomerGroup::query()->where('code', '!=', CustomerGroup::GUEST)->findOrFail($groupId);
            $company->forceFill(['customer_group_id' => $group?->id]);
        });
    }

    /**
     * @param  callable(CustomerCompany): void  $apply
     */
    private function change(User $actor, int $companyId, AuditAction $action, callable $apply): void
    {
        DB::transaction(function () use ($actor, $companyId, $action, $apply): void {
            $company = $this->guard->lockManaged($actor, $companyId);
            $apply($company);
            $fields = array_keys($company->getDirty());

            if ($fields === []) {
                return;
            }

            $company->save();
            $this->access->refreshCompany($company->id);
            $this->audit->record($action, $actor, $company, ['fields' => $fields]);
        });
    }
}
