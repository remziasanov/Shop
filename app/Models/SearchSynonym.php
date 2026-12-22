<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SearchSynonymFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A group of search words that find each other (SR-01).
 *
 * @property int $id
 * @property list<string> $words
 * @property bool $is_active
 */
class SearchSynonym extends Model
{
    /** @use HasFactory<SearchSynonymFactory> */
    use HasFactory;

    protected $fillable = ['words', 'is_active'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'words' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
