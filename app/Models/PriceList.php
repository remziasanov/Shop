<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\PriceListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * CP-02: a contract price list, assigned to customers or companies.
 *
 * @property int $id
 * @property string $name
 * @property string $code
 * @property CarbonInterface|null $expiry_notified_at
 * @property bool $is_active
 * @property CarbonInterface|null $valid_from
 * @property CarbonInterface|null $valid_until
 * @property string|null $note
 * @property int $version grows with every change of the rows
 * @property int|null $created_by_user_id
 */
#[Fillable(['name', 'code', 'is_active', 'valid_from', 'valid_until', 'note'])]
class PriceList extends Model
{
    /** @use HasFactory<PriceListFactory> */
    use HasFactory;

    protected $attributes = ['is_active' => true, 'version' => 1];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expiry_notified_at' => 'datetime',
            'is_active' => 'boolean',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'version' => 'integer',
            'created_by_user_id' => 'integer',
        ];
    }

    /**
     * @return HasMany<PriceListItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PriceListItem::class);
    }

    /** CP-08: how many buyers and companies the list is assigned to. */
    public function assignments(): int
    {
        return $this->customers()->count() + $this->companies()->count();
    }

    /**
     * @return HasMany<Customer, $this>
     */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    /**
     * @return HasMany<CustomerCompany, $this>
     */
    public function companies(): HasMany
    {
        return $this->hasMany(CustomerCompany::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
