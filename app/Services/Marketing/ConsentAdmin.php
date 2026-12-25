<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\AuditAction;
use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentSource;
use App\Models\Customer;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Support\AtomicRateLimiter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;

/**
 * What staff may do with consent (SB-10): withdraw it, look up the journal of an address from a complaint and reset the
 * delivery mark. Never give it. Rights are checked here, not only by the pages.
 */
final class ConsentAdmin
{
    /** Address lookups per staff member and hour. */
    public const LOOKUPS_PER_HOUR = 30;

    public function __construct(
        private readonly ConsentService $consent,
        private readonly DeliveryFailures $failures,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function revoke(User $actor, Customer $customer, MarketingChannel $channel, ?string $reason): bool
    {
        $this->authorize($actor, 'customers.update');

        $done = $this->consent->revoke($customer, $channel, MarketingConsentSource::Admin, staff: $actor, reason: $reason);

        if ($done) {
            $this->audit->record(AuditAction::MarketingConsentRevokedByStaff, $actor, $customer, ['channel' => $channel->value]);
        }

        return $done;
    }

    /**
     * The journal rows of an address, also of an anonymized customer. The journal action carries no address.
     *
     * @return Collection<int, MarketingConsent>
     *
     * @throws AuthorizationException no right, or too many lookups
     */
    public function lookup(User $actor, string $email): Collection
    {
        $this->authorize($actor, 'customers.view');

        if (AtomicRateLimiter::hit('marketing-lookup:'.$actor->id, 3600) > self::LOOKUPS_PER_HOUR) {
            throw new AuthorizationException(__('consent.admin.lookup_limit'));
        }

        $rows = MarketingConsent::query()->with('consentText')
            ->where('email_key', ConsentService::emailKey(trim($email)))
            ->orderByDesc('id')->limit(200)->get();

        $this->audit->record(AuditAction::MarketingConsentAddressChecked, $actor, null, ['rows' => $rows->count()]);

        return $rows;
    }

    public function resetDeliveryMark(User $actor, Customer $customer): void
    {
        $this->authorize($actor, 'customers.update');
        $this->failures->reset($customer);
        $this->audit->record(AuditAction::MarketingDeliveryMarkReset, $actor, $customer);
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }
}
