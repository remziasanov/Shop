<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\CustomerStatFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Order figures of one customer (SG-04), recalculated from the requests; kopecks.
 *
 * @property int $customer_id
 * @property int $orders_count
 * @property int $orders_total
 * @property CarbonInterface|null $first_order_at
 * @property CarbonInterface|null $last_order_at
 * @property int|null $last_order_id
 * @property string|null $last_channel
 * @property CarbonInterface|null $calculated_at
 */
class CustomerStat extends Model
{
    /** @use HasFactory<CustomerStatFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $primaryKey = 'customer_id';

    public $incrementing = false;

    protected $fillable = [
        'customer_id',
        'orders_count',
        'orders_total',
        'first_order_at',
        'last_order_at',
        'last_order_id',
        'last_channel',
        'calculated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'orders_count' => 'integer',
            'orders_total' => 'integer',
            'first_order_at' => 'datetime',
            'last_order_at' => 'datetime',
            'last_order_id' => 'integer',
            'calculated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
