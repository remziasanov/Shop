<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Jobs\AnonymizeCompanyPayers;
use App\Models\CompanyMember;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccountErasure;
use App\Services\System\Cleanup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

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

it('queues the anonymization of the payers of a closed company again when its job was lost (NF-175, CO-10)', function (): void {
    companiesOn();
    $blank = CompanyAccountErasure::blankRequisites();
    $closed = companyOf(makeCustomer());
    $closed->forceFill([...$blank, 'customer_id' => null, 'archived_at' => now()])->save();
    $done = companyOf(makeCustomer());
    $done->forceFill([...$blank, 'customer_id' => null, 'archived_at' => now()])->save();
    $archived = companyOf(makeCustomer(), ['name' => 'ООО «Просто в архиве»']);
    $archived->forceFill(['archived_at' => now()])->save();
    $order = function (int $companyId, ?array $company): Order {
        $order = Order::factory()->create();
        $order->forceFill(['customer_company_id' => $companyId, 'payer_snapshot' => ['company' => $company]])->save();

        return $order;
    };
    $old = ['name' => 'ИП Петров', 'inn' => '500100732259', 'kpp' => null, 'ogrn' => null, 'legal_address' => 'Москва'];
    $stale = $order($closed->id, $old);
    $order($done->id, $blank);
    // The name already is the placeholder, the rest is not: still to anonymize.
    $half = companyOf(makeCustomer());
    $half->forceFill([...$blank, 'customer_id' => null, 'archived_at' => now()])->save();
    $leftover = $order($half->id, [...$blank, 'inn' => '500100732259']);
    $order($done->id, null);
    $kept = $order($archived->id, $old);
    Queue::fake([AnonymizeCompanyPayers::class]);

    $summary = app(Cleanup::class)->run(microtime(true) + 30);

    expect($summary['company_payers'])->toBe(2);
    Queue::assertPushed(AnonymizeCompanyPayers::class, fn (AnonymizeCompanyPayers $job): bool => $job->companyId === $closed->id);
    Queue::assertPushed(AnonymizeCompanyPayers::class, fn (AnonymizeCompanyPayers $job): bool => $job->companyId === $half->id);

    (new AnonymizeCompanyPayers($closed->id))->handle();
    (new AnonymizeCompanyPayers($half->id))->handle();
    expect($leftover->refresh()->payer_snapshot['company']['inn'])->toBe('');

    expect($stale->refresh()->payer_snapshot['company']['inn'])->toBe('')
        ->and($kept->refresh()->payer_snapshot['company']['inn'])->toBe('500100732259')
        ->and(app(Cleanup::class)->run(microtime(true) + 30)['company_payers'])->toBe(0);
});

it('queues nothing and reads no company while companies were never on (NF-175)', function (): void {
    DB::enableQueryLog();

    expect(app(Cleanup::class)->run(microtime(true) + 30)['company_payers'])->toBe(0)
        ->and(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'customer_companies')))->toHaveCount(0);
});

it('logs a failed anonymization job without personal data (CO-10, NF-178)', function (): void {
    Log::spy();

    (new AnonymizeCompanyPayers(7))->failed(new RuntimeException('ИП Петров 500100732259'));

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['company' => 7, 'exception' => RuntimeException::class]
        && ! str_contains($message, 'Петров'));
});
