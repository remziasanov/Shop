<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TagKind;
use App\Enums\TagTone;
use Database\Factories\TagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * AR-02: a tag of requests or of customers.
 *
 * @property int $id
 * @property TagKind $kind
 * @property string $name
 * @property TagTone $tone
 * @property int $position
 */
#[Fillable(['kind', 'name', 'tone', 'position'])]
class Tag extends Model
{
    /** @use HasFactory<TagFactory> */
    use HasFactory;

    protected $attributes = ['position' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => TagKind::class,
            'tone' => TagTone::class,
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsToMany<Order, $this, OrderTag, 'pivot'>
     */
    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'order_tag')->using(OrderTag::class);
    }

    /**
     * @return BelongsToMany<Customer, $this, CustomerTag, 'pivot'>
     */
    public function customers(): BelongsToMany
    {
        return $this->belongsToMany(Customer::class, 'customer_tag')->using(CustomerTag::class);
    }
}
