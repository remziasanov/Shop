<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use Carbon\CarbonInterface;
use Database\Factories\CompanyMemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CO-02: a member of a company (or an invitation). Written by the company services only; the invitation token is stored
 * as a hash.
 *
 * @property int $id
 * @property int $customer_company_id
 * @property int|null $customer_id null until the invitation is accepted
 * @property CompanyRole $role
 * @property CompanyMemberStatus $status
 * @property bool $sees_all_orders
 * @property bool $notify_on_orders
 * @property string|null $invited_email
 * @property string|null $invite_token_hash
 * @property CarbonInterface|null $invite_expires_at
 * @property string|null $order_limit
 * @property int|null $invited_by_customer_id
 * @property CarbonInterface|null $joined_at
 */
#[Fillable(['customer_company_id', 'customer_id', 'role', 'status', 'sees_all_orders', 'notify_on_orders', 'invited_email', 'order_limit', 'joined_at'])]
#[Hidden(['invite_token_hash'])]
class CompanyMember extends Model
{
    /** @use HasFactory<CompanyMemberFactory> */
    use HasFactory;

    protected $attributes = ['sees_all_orders' => false, 'notify_on_orders' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_company_id' => 'integer',
            'customer_id' => 'integer',
            'role' => CompanyRole::class,
            'status' => CompanyMemberStatus::class,
            'sees_all_orders' => 'boolean',
            'notify_on_orders' => 'boolean',
            'invite_expires_at' => 'datetime',
            'order_limit' => 'decimal:2',
            'invited_by_customer_id' => 'integer',
            'joined_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CustomerCompany, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(CustomerCompany::class, 'customer_company_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'invited_by_customer_id');
    }
}
