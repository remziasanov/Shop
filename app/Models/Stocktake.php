<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StocktakeScope;
use App\Enums\StocktakeStatus;
use App\Enums\StocktakeUncounted;
use Carbon\CarbonInterface;
use Database\Factories\StocktakeFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * IV-02: a stocktake. State, number, counters, progress and `posted_*` are written by the stocktake services only.
 *
 * @property int $id
 * @property string $number
 * @property StocktakeStatus $status
 * @property StocktakeScope $scope
 * @property list<int>|null $category_ids
 * @property bool $include_open_orders
 * @property bool $hide_book_qty
 * @property StocktakeUncounted $uncounted
 * @property string|null $comment
 * @property CarbonInterface|null $snapshot_at
 * @property int $lines_total
 * @property int $lines_counted
 * @property int $lines_posted
 * @property string|null $file_path
 * @property string|null $file_name
 * @property int $progress_cursor
 * @property int $progress_done
 * @property int $progress_total
 * @property CarbonInterface|null $progress_at
 * @property string|null $error
 * @property int|null $created_by_user_id
 * @property int|null $posted_by_user_id
 * @property CarbonInterface|null $posted_at
 * @property int $version
 * @property CarbonInterface|null $created_at
 * @property Collection<int, StocktakeItem> $items
 */
class Stocktake extends Model
{
    /** @use HasFactory<StocktakeFactory> */
    use HasFactory;

    /** Column defaults, so a new model reads them before it is reloaded. */
    protected $attributes = ['status' => 'draft', 'scope' => 'all', 'include_open_orders' => true, 'hide_book_qty' => false, 'uncounted' => 'skip', 'lines_total' => 0, 'lines_counted' => 0, 'lines_posted' => 0, 'progress_cursor' => 0, 'progress_done' => 0, 'progress_total' => 0, 'version' => 1];

    protected $fillable = ['scope', 'category_ids', 'include_open_orders', 'hide_book_qty', 'uncounted', 'comment'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StocktakeStatus::class,
            'scope' => StocktakeScope::class,
            'category_ids' => 'array',
            'include_open_orders' => 'boolean',
            'hide_book_qty' => 'boolean',
            'uncounted' => StocktakeUncounted::class,
            'snapshot_at' => 'datetime',
            'lines_total' => 'integer',
            'lines_counted' => 'integer',
            'lines_posted' => 'integer',
            'progress_cursor' => 'integer',
            'progress_done' => 'integer',
            'progress_total' => 'integer',
            'progress_at' => 'datetime',
            'posted_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<StocktakeItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StocktakeItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }
}
