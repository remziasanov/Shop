<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CustomerSegmentMemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member of one build of a segment (SG-05); composite key, no timestamps.
 *
 * @property int $segment_id
 * @property int $customer_id
 * @property int $build_no
 */
class CustomerSegmentMember extends Model
{
    /** @use HasFactory<CustomerSegmentMemberFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $fillable = [
        'segment_id',
        'customer_id',
        'build_no',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'segment_id' => 'integer',
            'customer_id' => 'integer',
            'build_no' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<CustomerSegment, $this>
     */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(CustomerSegment::class, 'segment_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
