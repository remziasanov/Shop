<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Search\SearchExpander;
use Database\Factories\SearchSynonymFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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

    protected static function booted(): void
    {
        // SR-03: the cached synonym map follows every change, after the change is visible to other requests.
        $forget = fn () => DB::afterCommit(fn () => SearchExpander::forget());
        static::saved($forget);
        static::deleted($forget);
    }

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
