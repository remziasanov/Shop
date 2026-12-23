<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AdminTable;
use Database\Factories\AdminTableViewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * RP-21: a saved view of an admin table; `user_id` null = shared.
 *
 * @property int $id
 * @property AdminTable $table_key
 * @property int|null $user_id
 * @property string $name
 * @property array<string, mixed> $state
 * @property int $position
 * @property-read User|null $user
 */
class AdminTableView extends Model
{
    /** @use HasFactory<AdminTableViewFactory> */
    use HasFactory;

    protected $fillable = ['table_key', 'user_id', 'name', 'state', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['table_key' => AdminTable::class, 'user_id' => 'integer', 'state' => 'array', 'position' => 'integer'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
