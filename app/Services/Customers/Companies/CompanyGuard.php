<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Exceptions\CompanyException;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\User;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The checks of the company operations. Every change locks the company row first and then reads the members, so two
 * concurrent changes are serialized (CO-04, NF-180). Call inside a transaction.
 */
final class CompanyGuard
{
    public function __construct(private readonly PermissionService $permissions) {}

    /**
     * The locked company, when the actor may manage it: a manager of the company, or staff with `companies.update`.
     *
     * @throws ModelNotFoundException a customer who is no member (404, as a company of somebody else)
     * @throws AuthorizationException a member or a staff user without the right
     */
    public function lockManaged(Customer|User $actor, int $companyId): CustomerCompany
    {
        $company = CustomerCompany::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();

        if ($actor instanceof User) {
            $this->assertStaff($actor);

            return $company;
        }

        $member = $this->activeMember($company->id, $actor->id);

        if ($member === null) {
            throw (new ModelNotFoundException)->setModel(CustomerCompany::class, [$companyId]);
        }

        if (! $member->role->mayManage()) {
            throw new AuthorizationException;
        }

        return $company;
    }

    /** @throws AuthorizationException */
    public function assertStaff(User $actor, string $permission = 'companies.update'): void
    {
        if (! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }

    public function activeMember(int $companyId, int $customerId): ?CompanyMember
    {
        return CompanyMember::query()->where('customer_company_id', $companyId)->where('customer_id', $customerId)
            ->where('status', CompanyMemberStatus::Active->value)->lockForUpdate()->first();
    }

    /**
     * CO-02: companies of one customer are limited; the caller holds the lock of the customer row.
     *
     * @throws CompanyException
     */
    public function assertRoomForCompany(int $customerId): void
    {
        $limit = app(B2bSettings::class)->companies_per_customer;
        $count = DB::table('company_members as m')->join('customer_companies as c', 'c.id', '=', 'm.customer_company_id')
            ->where('m.customer_id', $customerId)->where('m.status', '!=', CompanyMemberStatus::Invited->value)
            ->whereNull('c.archived_at')->count();

        if ($count >= $limit) {
            throw new CompanyException(__('b2b.companies.errors.companies_limit', ['limit' => $limit]));
        }
    }

    /**
     * CO-02: members and unanswered invitations of one company are limited.
     *
     * @throws CompanyException
     */
    public function assertRoomForMember(int $companyId): void
    {
        $limit = app(B2bSettings::class)->company_members_max;
        $count = CompanyMember::query()->where('customer_company_id', $companyId)
            ->where(fn ($query) => $query->where('status', '!=', CompanyMemberStatus::Invited->value)->orWhere('invite_expires_at', '>', Carbon::now()))
            ->count();

        if ($count >= $limit) {
            throw new CompanyException(__('b2b.companies.errors.members_limit', ['limit' => $limit]));
        }
    }

    /**
     * CO-04: the last manager is neither removed nor demoted.
     *
     * @throws CompanyException
     */
    public function assertNotLastOwner(CompanyMember $member): void
    {
        if ($member->role !== CompanyRole::Owner || $member->status !== CompanyMemberStatus::Active) {
            return;
        }

        $others = CompanyMember::query()->where('customer_company_id', $member->customer_company_id)->where('id', '!=', $member->id)
            ->where('role', CompanyRole::Owner->value)->where('status', CompanyMemberStatus::Active->value)->lockForUpdate()->get(['id']);

        if ($others->isEmpty()) {
            throw new CompanyException(__('b2b.companies.errors.last_owner'));
        }
    }

    /**
     * CO-04: the main manager is always an active manager; when it stops being one, the earliest joined takes over.
     */
    public function syncPrimaryManager(CustomerCompany $company): void
    {
        $owners = CompanyMember::query()->where('customer_company_id', $company->id)->where('role', CompanyRole::Owner->value)
            ->where('status', CompanyMemberStatus::Active->value)->whereNotNull('customer_id')->orderBy('joined_at')->orderBy('id')->lockForUpdate()->get();

        if ($company->customer_id !== null && $owners->contains(fn (CompanyMember $m): bool => $m->customer_id === $company->customer_id)) {
            return;
        }

        $company->forceFill(['customer_id' => $owners->first()?->customer_id])->save();
    }
}
