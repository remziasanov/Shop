<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CreditAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * CR-02: the deferred payment terms of a customer or of a company (exactly one of the two). The terms are not mass
 * assignable: only the credit service writes them.
 *
 * @property int $id
 * @property int|null $customer_id
 * @property int|null $customer_company_id
 * @property string $credit_limit
 * @property int $term_days
 * @property bool $is_active
 * @property string|null $note
 * @property int|null $updated_by_user_id
 */
#[Fillable(['customer_id', 'customer_company_id', 'note'])]
class CreditAccount extends Model
{
    /** @use HasFactory<CreditAccountFactory> */
    use HasFactory;

    protected $attributes = ['credit_limit' => '0.00', 'is_active' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'customer_company_id' => 'integer',
            'credit_limit' => 'decimal:2',
            'term_days' => 'integer',
            'is_active' => 'boolean',
            'updated_by_user_id' => 'integer',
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
     * @return BelongsTo<CustomerCompany, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(CustomerCompany::class, 'customer_company_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
