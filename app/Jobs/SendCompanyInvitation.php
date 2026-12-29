<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\CompanyMemberStatus;
use App\Mail\CompanyInvitationMail;
use App\Models\CompanyMember;
use App\Services\Customers\Companies\CompanyInvitationService;
use App\Services\Notifications\MailDeliveryException;
use App\Settings\GeneralSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * CO-07, NF-177: the letter of an invitation. The job carries the row id only; the token is made here, its hash is
 * stored, and the link exists in the letter alone.
 */
class SendCompanyInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $memberId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $member = CompanyMember::query()->with('company')->find($this->memberId);

        if ($member === null || $member->status !== CompanyMemberStatus::Invited || $member->invited_email === null || $member->company === null) {
            return;
        }

        $token = Str::random(48);
        $member->forceFill(['invite_token_hash' => CompanyInvitationService::hash($token)])->save();

        Mail::to($member->invited_email)->send(new CompanyInvitationMail(
            app(GeneralSettings::class)->shop_name,
            CompanyInvitationMail::defang($member->company->name),
            $member->role->label(),
            route('customer.company.invitation', ['token' => $token]),
        ));
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Company invitation was not sent', [
            'member' => $this->memberId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
