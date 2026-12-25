<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DeliveryCounterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * AH-03: a counter of one day. The primary key is (day, name): change it with a single conditional UPDATE, not through save().
 *
 * @property string $day Y-m-d
 * @property string $name
 * @property int $value
 */
class DeliveryCounter extends Model
{
    /** @use HasFactory<DeliveryCounterFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    protected $fillable = ['day', 'name', 'value'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'integer',
        ];
    }
}
