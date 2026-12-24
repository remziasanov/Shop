<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DocumentSequenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * NF-112: the counter of warehouse document numbers (receipt, stocktake, return), as `order_sequences` for requests.
 * `last_number` is moved by the number generator only.
 *
 * @property int $id
 * @property string $type
 * @property int $last_number
 */
class DocumentSequence extends Model
{
    /** @use HasFactory<DocumentSequenceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['type'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_number' => 'integer',
        ];
    }
}
