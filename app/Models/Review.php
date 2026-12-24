<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReviewStatus;
use Carbon\CarbonInterface;
use Database\Factories\ReviewFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A review of a product (TZ section 38, RV-31). Only the author's `rating` and `body` are fillable (RV-08): status,
 * moderation, author and purchase fields are written by the review services.
 *
 * @property int $id
 * @property string $uuid
 * @property int $product_id
 * @property int|null $variant_id
 * @property string|null $variant_label
 * @property int|null $customer_id
 * @property int|null $order_id
 * @property string $author_key RV-09
 * @property string $author_name RV-29: «Анна П.»
 * @property int $rating 1–5
 * @property string|null $body
 * @property ReviewStatus $status
 * @property list<string>|null $flags ReviewFlag values
 * @property bool $verified_purchase
 * @property string|null $reject_reason
 * @property string|null $reject_comment
 * @property string|null $reply
 * @property int|null $replied_by_user_id
 * @property CarbonInterface|null $replied_at
 * @property int|null $moderated_by_user_id
 * @property CarbonInterface|null $moderated_at
 * @property CarbonInterface|null $published_at first publication
 * @property CarbonInterface|null $edited_at
 * @property bool $resubmitted
 * @property CarbonInterface $consent_at
 * @property string|null $notify_email RV-25: the confirmed e-mail of a guest, encrypted
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Product $product
 * @property-read Customer|null $customer
 * @property-read Order|null $order
 * @property-read Collection<int, ReviewPhoto> $photos
 * @property-read Collection<int, ReviewEvent> $events
 */
class Review extends Model
{
    /** @use HasFactory<ReviewFactory> */
    use HasFactory;

    protected $attributes = ['status' => 'pending', 'verified_purchase' => false, 'resubmitted' => false];

    protected $fillable = ['rating', 'body'];

    /** @var list<string> */
    protected $hidden = ['notify_email', 'author_key'];

    protected static function booted(): void
    {
        static::creating(function (Review $review): void {
            if (empty($review->uuid)) {
                $review->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'variant_id' => 'integer',
            'customer_id' => 'integer',
            'order_id' => 'integer',
            'rating' => 'integer',
            'status' => ReviewStatus::class,
            'flags' => 'array',
            'verified_purchase' => 'boolean',
            'replied_by_user_id' => 'integer',
            'replied_at' => 'datetime',
            'moderated_by_user_id' => 'integer',
            'moderated_at' => 'datetime',
            'published_at' => 'datetime',
            'edited_at' => 'datetime',
            'resubmitted' => 'boolean',
            'consent_at' => 'datetime',
            'notify_email' => 'encrypted',
        ];
    }

    public function isPublished(): bool
    {
        return $this->status === ReviewStatus::Published;
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function repliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function moderatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by_user_id');
    }

    /**
     * @return HasMany<ReviewPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(ReviewPhoto::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return HasMany<ReviewEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ReviewEvent::class)->orderBy('id');
    }
}
