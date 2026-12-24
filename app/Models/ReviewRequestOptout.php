<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ReviewRequestOptoutFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An e-mail that refused review reminders (RV-27): only an HMAC key of the address is stored.
 *
 * @property int $id
 * @property string $email_key
 * @property CarbonInterface|null $created_at
 */
class ReviewRequestOptout extends Model
{
    /** @use HasFactory<ReviewRequestOptoutFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['email_key'];
}
