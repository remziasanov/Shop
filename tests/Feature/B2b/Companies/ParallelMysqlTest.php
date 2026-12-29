<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyInvitationService;
use App\Services\Customers\Companies\CompanyMemberService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
 * NF-180: real parallelism (two processes, two MySQL connections). SQLite ignores FOR UPDATE, so these run on MySQL only.
 * The test process plays the first request and keeps its transaction open; the child has to wait and then works on the
 * committed result.
 */

beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

function companyWorker(string ...$arguments): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), ...$arguments], base_path());
    $process->setTimeout(60);
    $process->start();

    return $process;
}

it('gives one membership when one invitation is accepted twice at once', function (): void {
    companiesOn();
    $company = companyOf(makeCustomer());
    $boris = makeCustomer(['email' => 'boris@example.com']);
    $token = str_repeat('a', 48);
    $member = CompanyMember::factory()->create(['customer_company_id' => $company->id, 'customer_id' => null, 'status' => CompanyMemberStatus::Invited, 'invited_email' => 'boris@example.com', 'joined_at' => null]);
    $member->forceFill(['invite_token_hash' => CompanyInvitationService::hash($token), 'invite_expires_at' => now()->addDay()])->save();

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(CompanyInvitationService::class)->accept($boris, $token);

    $child = companyWorker('company-accept', (string) $boris->id, $token);
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and(CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', $boris->id)->count())->toBe(1)
        ->and(CompanyMember::query()->where('customer_company_id', $company->id)->count())->toBe(2);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('never leaves a company without a manager when two of them step down at once', function (): void {
    companiesOn();
    $first = makeCustomer();
    $second = makeCustomer();
    $company = companyOf($first);
    $other = addMember($company, $second, CompanyRole::Owner);
    $mine = memberOf($company, $first);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(CompanyMemberService::class)->update($first, $company->id, $mine->id, ['role' => CompanyRole::Buyer]);

    $child = companyWorker('company-demote', (string) $company->id, (string) $other->id, (string) $second->id);
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and(CompanyMember::query()->where('customer_company_id', $company->id)->where('role', CompanyRole::Owner->value)->count())->toBe(1)
        ->and($company->refresh()->customer_id)->toBe($second->id);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('stops the checkout of a member removed while it waits for the company (CO-04, CO-08)', function (): void {
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    companiesOn();
    $owner = makeCustomer();
    $buyer = makeCustomer();
    $company = companyOf($owner);
    $member = addMember($company, $buyer);
    $buyer->forceFill(['active_company_id' => $company->id])->save();
    $cart = companyCart($buyer->refresh(), sellable());

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(CompanyMemberService::class)->remove($owner, $company->id, $member->id);

    // The child reads the membership while the removal is not committed, then has to wait for it.
    $child = companyWorker('company-checkout', (string) $cart->id, (string) $buyer->id);
    $child->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'READ') || str_contains($output, 'NONE'));
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('READ CHANGED')
        ->and(Order::query()->count())->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
