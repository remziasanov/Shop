<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Models\CompanyMember;
use App\Services\System\Cleanup;
use Illuminate\Support\Facades\DB;

/*
 * NF-175: `shop:cleanup` removes the invitations nobody accepted within their 7 days.
 */

function invitation(object $company, string $email, mixed $expiresAt): CompanyMember
{
    $member = CompanyMember::factory()->create(['customer_company_id' => $company->id, 'customer_id' => null, 'status' => CompanyMemberStatus::Invited, 'invited_email' => $email, 'joined_at' => null]);
    $member->forceFill(['invite_expires_at' => $expiresAt])->save();

    return $member;
}

it('removes only the expired invitations, also after companies were switched off again (NF-175, CO-07)', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    companiesOn(['companies_enabled' => false]);
    $company = companyOf(makeCustomer());
    addMember($company, makeCustomer());
    invitation($company, 'late@example.com', now()->subMinute());
    $open = invitation($company, 'open@example.com', now()->addDay());

    $summary = app(Cleanup::class)->run(microtime(true) + 30);

    expect($summary['company_invitations'])->toBe(1)
        ->and(CompanyMember::query()->whereNull('customer_id')->pluck('id')->all())->toBe([$open->id])
        ->and(CompanyMember::query()->count())->toBe(3);
});

it('asks the database nothing while companies were never on (NF-175)', function (): void {
    $company = companyOf(makeCustomer());
    invitation($company, 'late@example.com', now()->subDay());
    DB::enableQueryLog();

    $summary = app(Cleanup::class)->run(microtime(true) + 30);

    expect($summary['company_invitations'])->toBe(0)
        ->and(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'company_members')))->toHaveCount(0);
});
