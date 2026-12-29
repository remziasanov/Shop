<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\AuditAction;
use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Exceptions\CompanyException;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * CO-04: roles, settings and removal of the members of a company, by its manager or by staff (`companies.update`,
 * journalled).
 */
final class CompanyMemberService
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CompanyAccess $access,
        private readonly CompanyGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{role?: CompanyRole, sees_all_orders?: bool, order_limit?: string|null}  $data
     *
     * @throws CompanyException
     */
    public function update(Customer|User $actor, int $companyId, int $memberId, array $data): void
    {
        DB::transaction(function () use ($actor, $companyId, $memberId, $data): void {
            $company = $this->guard->lockManaged($actor, $companyId);
            $member = $this->member($company, $memberId);
            $role = $data['role'] ?? $member->role;

            if ($role !== $member->role && $role !== CompanyRole::Owner) {
                $this->guard->assertNotLastOwner($member);
            }

            $changes = ['role' => $role];

            if (array_key_exists('sees_all_orders', $data)) {
                $changes['sees_all_orders'] = $data['sees_all_orders'];
            }

            if (array_key_exists('order_limit', $data)) {
                $changes['order_limit'] = $this->limit($data['order_limit']);
            }

            $member->fill($changes)->save();
            $this->finish($actor, $company, AuditAction::CompanyMemberChanged, ['member_id' => $member->id, 'role' => $role->value]);
        }, self::ATTEMPTS);
    }

    /**
     * Removes a member or an invitation; the past orders stay with the company.
     *
     * @throws CompanyException
     */
    public function remove(Customer|User $actor, int $companyId, int $memberId): void
    {
        DB::transaction(function () use ($actor, $companyId, $memberId): void {
            $company = $this->guard->lockManaged($actor, $companyId);
            $member = $this->member($company, $memberId);
            $this->guard->assertNotLastOwner($member);
            $customerId = $member->customer_id;
            $member->delete();
            $this->finish($actor, $company, AuditAction::CompanyMemberRemoved, ['member_id' => $memberId], [$customerId]);
        }, self::ATTEMPTS);
    }

    /**
     * CO-07: a member leaves on their own.
     *
     * @throws CompanyException
     */
    public function leave(Customer $customer, int $companyId): void
    {
        DB::transaction(function () use ($customer, $companyId): void {
            $company = CustomerCompany::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $member = $this->guard->activeMember($company->id, $customer->id) ?? abort(404);
            $this->guard->assertNotLastOwner($member);
            $member->delete();
            $this->guard->syncPrimaryManager($company);
            $this->access->refresh([$customer->id]);
            $this->access->refreshCompany($company->id);
        }, self::ATTEMPTS);
    }

    /**
     * CO-04 «Передать руководство»: the member becomes a manager and the main one.
     *
     * @throws CompanyException
     */
    public function transfer(Customer $actor, int $companyId, int $memberId): void
    {
        DB::transaction(function () use ($actor, $companyId, $memberId): void {
            $company = $this->guard->lockManaged($actor, $companyId);
            $member = $this->member($company, $memberId);

            if ($member->status !== CompanyMemberStatus::Active || $member->customer_id === null) {
                throw new CompanyException(__('b2b.companies.errors.not_active'));
            }

            $member->fill(['role' => CompanyRole::Owner])->save();
            $company->forceFill(['customer_id' => $member->customer_id])->save();
            $this->access->refreshCompany($company->id);
        }, self::ATTEMPTS);
    }

    /** CO-11: the own switch of the letters about orders of buyers. */
    public function setNotify(Customer $customer, int $companyId, bool $notify): void
    {
        DB::transaction(function () use ($customer, $companyId, $notify): void {
            $company = $this->guard->lockManaged($customer, $companyId);
            CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', $customer->id)
                ->update(['notify_on_orders' => $notify]);
            $this->access->flush();
        }, self::ATTEMPTS);
    }

    /**
     * CO-09: staff add an existing customer.
     *
     * @throws CompanyException
     */
    public function add(User $actor, int $companyId, Customer $customer, CompanyRole $role): void
    {
        DB::transaction(function () use ($actor, $companyId, $customer, $role): void {
            $company = $this->guard->lockManaged($actor, $companyId);

            if ($customer->anonymized_at !== null) {
                throw new CompanyException(__('customers.errors.anonymized'));
            }

            if (CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', $customer->id)->exists()) {
                throw new CompanyException(__('b2b.companies.errors.already_member'));
            }

            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            $this->guard->assertRoomForCompany($customer->id);
            $this->guard->assertRoomForMember($company->id);
            CompanyMember::query()->create([
                'customer_company_id' => $company->id, 'customer_id' => $customer->id, 'role' => $role,
                'status' => CompanyMemberStatus::Active, 'joined_at' => now(),
            ]);
            $this->finish($actor, $company, AuditAction::CompanyMemberAdded, ['customer_id' => $customer->id, 'role' => $role->value], [$customer->id]);
        }, self::ATTEMPTS);
    }

    /**
     * CO-07: staff confirm a member who accepted an invitation while approval is required.
     *
     * @throws CompanyException
     */
    public function approve(User $actor, int $companyId, int $memberId): void
    {
        DB::transaction(function () use ($actor, $companyId, $memberId): void {
            $company = $this->guard->lockManaged($actor, $companyId);
            $member = $this->member($company, $memberId);

            if ($member->status !== CompanyMemberStatus::PendingApproval) {
                throw new CompanyException(__('b2b.companies.errors.not_pending'));
            }

            $member->fill(['status' => CompanyMemberStatus::Active])->save();
            $this->finish($actor, $company, AuditAction::CompanyMemberApproved, ['member_id' => $member->id], [$member->customer_id]);
        }, self::ATTEMPTS);
    }

    private function member(CustomerCompany $company, int $memberId): CompanyMember
    {
        return CompanyMember::query()->where('customer_company_id', $company->id)->whereKey($memberId)->lockForUpdate()->first()
            ?? abort(404);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<int|null>  $also
     */
    private function finish(Customer|User $actor, CustomerCompany $company, AuditAction $action, array $meta, array $also = []): void
    {
        $this->guard->syncPrimaryManager($company);
        $this->access->refresh($also);
        $this->access->refreshCompany($company->id);

        if ($actor instanceof User) {
            $this->audit->record($action, $actor, $company, $meta);
        }
    }

    /** A limit as typed (comma allowed); empty means none. */
    private function limit(?string $value): ?string
    {
        $value = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim((string) $value));

        if ($value === '') {
            return null;
        }

        if (preg_match('/\A\d{1,9}(\.\d{1,2})?\z/', $value) !== 1) {
            throw new CompanyException(__('b2b.companies.errors.limit_format'), 'order_limit');
        }

        return Money::toRubles(Money::fromRubles($value));
    }
}
