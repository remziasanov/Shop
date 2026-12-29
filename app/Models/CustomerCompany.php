<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use Database\Factories\CustomerCompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Company requisites of a customer (CA-10). Validation of INN / KPP / OGRN is the job of the requisites validator of
 * the cabinet; this model only stores the values. `customer_id` is the «main manager» (CO-02): always an active member
 * with the role owner, null once that account is gone.
 *
 * @property int $id
 * @property int|null $customer_id
 * @property string $name
 * @property string $inn
 * @property string|null $kpp
 * @property string|null $ogrn
 * @property string $legal_address
 * @property bool $is_blocked CO-09: cannot be chosen as «buying as»
 * @property string|null $blocked_reason
 * @property int|null $customer_group_id CO-06: a group pinned to the company
 * @property int|null $price_list_id CP-02
 * @property Carbon|null $archived_at CO-03
 */
#[Fillable(['name', 'inn', 'kpp', 'ogrn', 'legal_address'])]
class CustomerCompany extends Model
{
    /** @use HasFactory<CustomerCompanyFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // CO-02: the creator of a company is its first member with the role owner.
        static::created(function (CustomerCompany $company): void {
            if ($company->customer_id !== null) {
                CompanyMember::query()->create([
                    'customer_company_id' => $company->id,
                    'customer_id' => $company->customer_id,
                    'role' => CompanyRole::Owner,
                    'status' => CompanyMemberStatus::Active,
                    'joined_at' => $company->created_at,
                ]);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'is_blocked' => 'boolean',
            'customer_group_id' => 'integer',
            'price_list_id' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<CompanyMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(CompanyMember::class);
    }

    /**
     * The orders placed for the company (CO-05).
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_company_id');
    }

    /**
     * CP-02.
     *
     * @return BelongsTo<PriceList, $this>
     */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /**
     * CO-06.
     *
     * @return BelongsTo<CustomerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
    }
}
