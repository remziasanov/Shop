<?php

declare(strict_types=1);

namespace App\Services\B2b\Credit;

use App\Enums\AuditAction;
use App\Models\CreditAccount;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\User;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * CR-02: the terms of one customer or one company, set only by staff with `credit.manage`; every change of the limit,
 * the term and the activity is in the admin journal with the old and new values.
 */
final class CreditAccounts
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly CreditService $credit,
    ) {}

    public static function find(Customer|CustomerCompany $owner): ?CreditAccount
    {
        return CreditAccount::query()->where(self::column($owner), $owner->getKey())->first();
    }

    /**
     * @param  array{credit_limit: int|string, term_days: int|string, is_active?: bool, note?: string|null}  $data  money in rubles
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function save(User $actor, Customer|CustomerCompany $owner, array $data): CreditAccount
    {
        if (! $this->credit->enabled() || ! $this->permissions->allows($actor, 'credit.manage')) {
            throw new AuthorizationException;
        }

        if ($owner instanceof CustomerCompany && ! app(B2bSettings::class)->companies_enabled) {
            throw new AuthorizationException;
        }

        if ($owner instanceof Customer && $owner->anonymized_at !== null) {
            $this->fail('credit_limit', __('b2b.credit.errors.anonymized'));
        }

        try {
            $limit = Money::fromRubles(trim((string) $data['credit_limit']));
        } catch (InvalidArgumentException) {
            $this->fail('credit_limit', __('b2b.credit.errors.limit'));
        }

        // decimal(12,2).
        if ($limit < 0 || $limit > 999_999_999_999) {
            $this->fail('credit_limit', __('b2b.credit.errors.limit'));
        }

        $term = filter_var($data['term_days'], FILTER_VALIDATE_INT);

        if ($term === false || $term < 1 || $term > 365) {
            $this->fail('term_days', __('b2b.credit.errors.term'));
        }

        $note = trim((string) ($data['note'] ?? ''));

        if (mb_strlen($note) > 1000) {
            $this->fail('note', __('b2b.credit.errors.note'));
        }

        $saved = DB::transaction(function () use ($actor, $owner, $data, $limit, $term, $note): CreditAccount {
            $account = CreditAccount::query()->where(self::column($owner), $owner->getKey())->lockForUpdate()->first()
                ?? new CreditAccount([self::column($owner) => $owner->getKey()]);
            $old = $account->exists
                ? ['credit_limit' => $account->credit_limit, 'term_days' => $account->term_days, 'is_active' => $account->is_active]
                : ['credit_limit' => null, 'term_days' => null, 'is_active' => null];
            $new = ['credit_limit' => Money::toRubles($limit), 'term_days' => $term, 'is_active' => (bool) ($data['is_active'] ?? true)];

            $account->forceFill($new + ['note' => $note === '' ? null : $note, 'updated_by_user_id' => $actor->id])->save();

            $changes = [];

            foreach ($new as $key => $value) {
                if ($old[$key] !== $value) {
                    $changes[$key] = [$old[$key], $value];
                }
            }

            if ($changes !== []) {
                $this->audit->record(AuditAction::CreditAccountChanged, $actor, $account, [
                    'changes' => $changes, self::column($owner) => $owner->getKey(),
                ]);
            }

            return $account;
        });

        // CR-02: with terms the owner of a single company buys «as the company» like with a price list (CO-05).
        if ($owner instanceof CustomerCompany) {
            app(CompanyAccess::class)->refreshCompany($owner->id);
        }

        return $saved;
    }

    /** NF-178: an erased customer or a closed company keeps the snapshot of its orders, the terms stop. */
    public static function deactivate(string $column, int $ownerId): void
    {
        CreditAccount::query()->where($column, $ownerId)->toBase()->update(['is_active' => false, 'note' => null, 'updated_at' => now()]);
    }

    /**
     * @return 'customer_id'|'customer_company_id'
     */
    private static function column(Customer|CustomerCompany $owner): string
    {
        return $owner instanceof Customer ? 'customer_id' : 'customer_company_id';
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
