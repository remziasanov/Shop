<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StaffSignInChannel;
use App\Enums\StaffSignInMethod;
use App\Enums\StaffSignInReason;
use App\Enums\StaffSignInResult;
use App\Services\Users\StaffSignInJournal;
use Database\Factories\StaffSignInFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of the staff sign-in journal (LJ-02). Written only by {@see StaffSignInJournal}.
 *
 * @property int|null $user_id
 * @property string|null $login_hash
 * @property StaffSignInChannel $channel
 * @property StaffSignInResult $result
 * @property StaffSignInReason|null $reason
 * @property StaffSignInMethod|null $method
 * @property string|null $ip
 * @property string|null $device_hash
 * @property bool $new_device
 * @property string|null $user_agent
 * @property Carbon $created_at
 */
class StaffSignIn extends Model
{
    /** @use HasFactory<StaffSignInFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'login_hash', 'channel', 'result', 'reason', 'method', 'ip', 'device_hash', 'new_device', 'user_agent', 'created_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'channel' => StaffSignInChannel::class,
            'result' => StaffSignInResult::class,
            'reason' => StaffSignInReason::class,
            'method' => StaffSignInMethod::class,
            'new_device' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
