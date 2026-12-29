<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Exceptions\CompanyException;
use App\Jobs\SendCompanyInvitation;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Services\Customers\EmailNormalizer;
use App\Settings\B2bSettings;
use App\Support\AtomicRateLimiter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CO-07: invitations by e-mail. The token is created when the letter is sent and only its hash is stored (NF-177); the
 * link works 7 days, once, and only for the owner of the confirmed address.
 */
final class CompanyInvitationService
{
    public const TTL_DAYS = 7;

    public const PER_CUSTOMER_PER_DAY = 10;

    public const UNANSWERED_PER_ADDRESS = 3;

    private const PURGE_CHUNK = 1000;

    private const ATTEMPTS = 3;

    public function __construct(private readonly CompanyAccess $access, private readonly CompanyGuard $guard) {}

    /**
     * @throws CompanyException
     */
    public function invite(Customer $actor, int $companyId, string $email, CompanyRole $role): void
    {
        $email = EmailNormalizer::normalize($email)
            ?? throw new CompanyException(__('b2b.companies.errors.email'), 'email');

        if (! $actor->hasVerifiedEmail()) {
            throw new CompanyException(__('b2b.companies.errors.verify_first'), 'email');
        }

        DB::transaction(function () use ($actor, $companyId, $email, $role): void {
            $company = $this->guard->lockManaged($actor, $companyId);

            if ($company->archived_at !== null || $company->is_blocked) {
                throw new CompanyException(__('b2b.companies.errors.unavailable'), 'email');
            }

            if ($this->isMember($company, $email)) {
                throw new CompanyException(__('b2b.companies.errors.already_member'), 'email');
            }

            // A second invitation of the same address to the company replaces the first one.
            $this->pendingFor($email)->where('customer_company_id', $company->id)->each(fn (CompanyMember $m) => $m->delete());
            $this->guard->assertRoomForMember($company->id);
            $this->assertQuota($actor, $email);

            $member = new CompanyMember([
                'customer_company_id' => $company->id, 'role' => $role, 'status' => CompanyMemberStatus::Invited, 'invited_email' => $email,
            ]);
            $member->forceFill(['invited_by_customer_id' => $actor->id, 'invite_expires_at' => now()->addDays(self::TTL_DAYS)])->save();
            SendCompanyInvitation::dispatch($member->id)->afterCommit();
        }, self::ATTEMPTS);
    }

    /**
     * The invitation behind a link, when it can still be accepted.
     */
    public function find(string $token): ?CompanyMember
    {
        if ($token === '' || strlen($token) > 100) {
            return null;
        }

        return CompanyMember::query()->where('invite_token_hash', self::hash($token))
            ->where('status', CompanyMemberStatus::Invited->value)->where('invite_expires_at', '>', Carbon::now())
            ->with('company')->first();
    }

    /**
     * @return CompanyMemberStatus active, or pending_approval while staff confirm
     *
     * @throws CompanyException
     */
    public function accept(Customer $customer, string $token): CompanyMemberStatus
    {
        $found = $this->find($token) ?? throw new CompanyException(__('b2b.companies.errors.invitation_invalid'));

        return DB::transaction(function () use ($customer, $found): CompanyMemberStatus {
            $company = CustomerCompany::query()->whereKey($found->customer_company_id)->lockForUpdate()->firstOrFail();
            // Read again under the lock: a second accept of the same link finds it used (NF-180).
            $member = CompanyMember::query()->whereKey($found->id)->lockForUpdate()->first();

            if ($member === null || $member->status !== CompanyMemberStatus::Invited || $member->invite_expires_at?->isPast() !== false
                || $company->archived_at !== null || $company->is_blocked) {
                throw new CompanyException(__('b2b.companies.errors.invitation_invalid'));
            }

            $mine = EmailNormalizer::normalize($customer->email);

            if (! $customer->hasVerifiedEmail() || $mine === null || $member->invited_email === null || ! hash_equals($member->invited_email, $mine)) {
                throw new CompanyException(__('b2b.companies.errors.wrong_address'));
            }

            if (CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', $customer->id)->exists()) {
                throw new CompanyException(__('b2b.companies.errors.already_member'));
            }

            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            $this->guard->assertRoomForCompany($customer->id);

            $status = app(B2bSettings::class)->company_invites_need_approval ? CompanyMemberStatus::PendingApproval : CompanyMemberStatus::Active;
            $member->forceFill([
                'customer_id' => $customer->id, 'status' => $status, 'joined_at' => now(),
                'invite_token_hash' => null, 'invite_expires_at' => null,
            ])->save();
            $this->access->refresh([$customer->id]);
            $this->access->refreshCompany($company->id);

            return $status;
        }, self::ATTEMPTS);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * NF-175: the step of `shop:cleanup` that removes invitations nobody accepted in time, in chunks. No query while
     * companies were never switched on. Invited rows belong to no account, so no «in companies» mark changes.
     */
    public function purgeExpired(float $deadline): int
    {
        if (! app(B2bSettings::class)->companies_seen) {
            return 0;
        }

        $purged = 0;

        do {
            $ids = CompanyMember::query()->where('status', CompanyMemberStatus::Invited->value)
                ->where('invite_expires_at', '<=', Carbon::now())->orderBy('id')->limit(self::PURGE_CHUNK)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : CompanyMember::query()->whereKey($ids->all())->where('status', CompanyMemberStatus::Invited->value)->delete();
            $purged += $deleted;
        } while ($deleted === self::PURGE_CHUNK && microtime(true) < $deadline);

        return $purged;
    }

    /**
     * Unexpired invitations of an address; compared in PHP, as the collation of MySQL ignores accents (D-392).
     *
     * @return Collection<int, CompanyMember>
     */
    private function pendingFor(string $email): Collection
    {
        return CompanyMember::query()->where('invited_email', $email)->where('status', CompanyMemberStatus::Invited->value)
            ->where('invite_expires_at', '>', Carbon::now())->get()
            ->filter(fn (CompanyMember $m): bool => $m->invited_email === $email)->values();
    }

    private function isMember(CustomerCompany $company, string $email): bool
    {
        return CompanyMember::query()->where('customer_company_id', $company->id)->whereNotNull('customer_id')->with('customer')->get()
            ->contains(fn (CompanyMember $m): bool => EmailNormalizer::normalize($m->customer?->email) === $email);
    }

    /**
     * Daily limits of one customer and of the whole shop and the unanswered ones of one address; the answer never tells
     * whether an account exists.
     *
     * @throws CompanyException
     */
    private function assertQuota(Customer $actor, string $email): void
    {
        if ($this->pendingFor($email)->count() >= self::UNANSWERED_PER_ADDRESS) {
            throw new CompanyException(__('b2b.companies.errors.invite_limit'), 'email');
        }

        $mine = 'company-invite:customer:'.$actor->id;

        if (AtomicRateLimiter::hit($mine, 86400) > self::PER_CUSTOMER_PER_DAY) {
            throw new CompanyException(__('b2b.companies.errors.invite_limit'), 'email');
        }

        if (AtomicRateLimiter::hit('company-invite:shop', 86400) > app(B2bSettings::class)->company_invites_per_day) {
            AtomicRateLimiter::decrement($mine, 86400);

            throw new CompanyException(__('b2b.companies.errors.invite_limit'), 'email');
        }
    }
}
