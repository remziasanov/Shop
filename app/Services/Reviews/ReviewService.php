<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewAction;
use App\Enums\ReviewPublishMode;
use App\Enums\ReviewStatus;
use App\Exceptions\ReviewException;
use App\Models\Customer;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\ReviewEvent;
use App\Models\ReviewPhoto;
use App\Services\Catalog\CatalogVersion;
use App\Services\Customers\EmailNormalizer;
use App\Settings\ReviewSettings;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What an author does with a review: create, edit and delete (RV-06…RV-09). Who may write one is decided by
 * {@see ReviewEligibility}; this class re-checks ownership and the edit window itself.
 */
final class ReviewService
{
    public const PER_AUTHOR_HOUR = 3;

    public const PER_AUTHOR_DAY = 10;

    public const PER_IP_DAY = 20;

    public const TEXT_MIN = 10;

    public function __construct(
        private readonly ReviewSettings $settings,
        private readonly ReviewPurchases $purchases,
        private readonly ReviewPhotos $photos,
        private readonly ReviewRatings $ratings,
        private readonly ReviewNotifications $notifications,
        private readonly ReviewMarks $marks,
    ) {}

    /**
     * @throws ReviewException already reviewed (409), a limit (429) or a refused photo
     */
    public function create(Product $product, ReviewAuthor $author, ReviewData $data, string $ip): Review
    {
        $this->assertContent($data);
        $keys = $this->assertNotReviewed($product, $author);
        $this->assertResubmittable($this->marks->used($product->id, $keys));
        $this->assertLimits($author->key, $ip);

        $body = ReviewText::clean($data->body);
        $files = $this->settings->photos_enabled ? $data->photos : [];
        $purchase = $this->purchase($product, $author);
        $name = ReviewAuthorName::display($author->name, $this->settings->author_name_format);
        // RV-11: the name is as public as the text, so the shown name of an account is checked as well.
        $flags = ReviewScreening::flags($body, $author->guest ? $author->name : $name, $this->settings->stop_words);

        // The slow work first, into a folder of its own: the review, its photos and its event are then written at once.
        $staged = $this->photos->stage($files);
        $reviewId = null;
        $committed = false;

        try {
            return DB::transaction(function () use ($product, $author, $data, $body, $purchase, $name, $flags, $keys, $staged, &$reviewId, &$committed): Review {
                // Registered first: whatever runs after the commit and fails must not take the files of a saved review.
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                });
                $this->ratings->lock($product->id);
                $used = $this->marks->used($product->id, $keys);
                $this->assertResubmittable($used);

                $review = new Review(['rating' => $data->rating, 'body' => $body]);
                $review->forceFill([
                    'product_id' => $product->id,
                    'customer_id' => $author->customer?->id,
                    'order_id' => $purchase?->order_id,
                    'variant_id' => $purchase?->variant_id,
                    'variant_label' => $purchase?->variant_label,
                    'author_key' => $author->key,
                    'author_name' => $name,
                    'notify_email' => $author->customer === null ? $author->email : null,
                    'verified_purchase' => $purchase !== null,
                    'flags' => $flags === [] ? null : $flags,
                    // RV-09: after a removed decision this is the one resubmission.
                    'resubmitted' => $used !== null,
                    'consent_at' => now(),
                ])->save();
                $reviewId = $review->id;

                foreach ($this->photos->keep($staged, $review->id) as $sort => $photo) {
                    ReviewPhoto::query()->create($photo + ['review_id' => $review->id, 'sort' => $sort]);
                }

                if ($used !== null) {
                    $this->marks->consume($product->id, $keys);
                }

                $publish = $used === null && $this->settings->publish_mode === ReviewPublishMode::Instant && $flags === []
                    && ! ($staged !== [] && $this->settings->photos_need_moderation);

                if ($publish) {
                    $review->forceFill(['status' => ReviewStatus::Published, 'published_at' => now()])->save();
                    $this->ratings->refresh($review->product_id);
                    DB::afterCommit(fn () => CatalogVersion::bump());
                }

                $this->log($review, ReviewAction::Created);
                $this->notifications->staff($review);

                return $review;
            });
        } catch (Throwable $e) {
            if (! $committed) {
                $this->photos->discard($staged);

                if ($reviewId !== null) {
                    $this->photos->deleteDirectory($reviewId);
                }
            }

            // RV-09: a parallel submit of the same author won.
            if ($e instanceof UniqueConstraintViolationException) {
                throw new ReviewException(__('reviews.errors.already'), 409);
            }

            throw $e;
        }
    }

    /** RV-09: whether this author may edit this review now. */
    public function canEdit(Review $review): bool
    {
        if ($review->status === ReviewStatus::Rejected) {
            return ! $review->resubmitted;
        }

        $window = min(1440, max(0, $this->settings->edit_window_minutes));

        if ($window === 0 || $review->status === ReviewStatus::Hidden) {
            return false;
        }

        return $review->status === ReviewStatus::Pending
            || $review->created_at === null
            || $review->created_at->copy()->addMinutes($window)->isFuture();
    }

    /**
     * @throws ReviewException not the author (404), not editable or a refused photo
     */
    public function update(Review $review, Customer $customer, ReviewData $data): Review
    {
        $this->assertOwner($review, $customer);
        $this->assertContent($data);

        if (! $this->canEdit($review)) {
            throw new ReviewException(__('reviews.errors.not_editable'), 403);
        }

        $body = ReviewText::clean($data->body);
        $files = $this->settings->photos_enabled ? $data->photos : [];
        $existing = $review->photos()->get();
        $kept = $existing->reject(fn (ReviewPhoto $photo): bool => in_array($photo->id, $data->removePhotos, true));

        if ($kept->count() + count($files) > ReviewPhotos::MAX_PER_REVIEW) {
            throw new ReviewException(__('reviews.errors.photos_limit', ['max' => ReviewPhotos::MAX_PER_REVIEW]));
        }

        $added = $this->photos->process($review->id, $files);
        $removed = [];

        try {
            DB::transaction(function () use ($review, $data, $body, $added, &$removed): void {
                $this->ratings->lock($review->product_id);
                $locked = Review::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();

                if (! $this->canEdit($locked)) {
                    throw new ReviewException(__('reviews.errors.not_editable'), 403);
                }

                foreach ($locked->photos()->whereKey($data->removePhotos)->get() as $photo) {
                    $removed[] = ['path' => $photo->path, 'thumb_path' => $photo->thumb_path];
                    $photo->delete();
                }

                $sort = (int) $locked->photos()->max('sort');

                foreach ($added as $photo) {
                    ReviewPhoto::query()->create($photo + ['review_id' => $locked->id, 'sort' => ++$sort]);
                }

                if ($locked->photos()->count() > ReviewPhotos::MAX_PER_REVIEW) {
                    throw new ReviewException(__('reviews.errors.photos_limit', ['max' => ReviewPhotos::MAX_PER_REVIEW]));
                }

                $previous = $locked->status;
                $flags = ReviewScreening::flags($body, $locked->author_name, $this->settings->stop_words);
                $status = match (true) {
                    $previous !== ReviewStatus::Published => ReviewStatus::Pending,
                    $this->settings->publish_mode === ReviewPublishMode::Moderated, $flags !== [],
                    $this->settings->photos_need_moderation && $locked->photos()->exists() => ReviewStatus::Pending,
                    default => ReviewStatus::Published,
                };

                $locked->fill(['rating' => $data->rating, 'body' => $body]);
                $locked->forceFill([
                    'status' => $status,
                    'flags' => $flags === [] ? null : $flags,
                    'edited_at' => now(),
                    'resubmitted' => $locked->resubmitted || $previous === ReviewStatus::Rejected,
                ])->save();

                if ($previous === ReviewStatus::Published) {
                    $this->ratings->refresh($locked->product_id);
                    DB::afterCommit(fn () => CatalogVersion::bump());
                }

                $this->log($locked, ReviewAction::Edited);

                if ($status === ReviewStatus::Pending && $previous !== ReviewStatus::Pending) {
                    $this->notifications->staff($locked);
                }
            }, 3);
        } catch (Throwable $e) {
            $this->photos->deletePaths($added);

            throw $e;
        }

        $this->photos->deletePaths($removed);

        return $review->refresh();
    }

    /**
     * RV-09, RV-22: an author may always delete their own review.
     */
    public function delete(Review $review, Customer $customer): void
    {
        $this->assertOwner($review, $customer);

        DB::transaction(function () use ($review): void {
            $this->ratings->lock($review->product_id);
            $locked = Review::query()->whereKey($review->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $published = $locked->status === ReviewStatus::Published;
            $this->marks->keep($locked);
            $locked->delete();

            if ($published) {
                $this->ratings->refresh($review->product_id);
                DB::afterCommit(fn () => CatalogVersion::bump());
            }

            DB::afterCommit(fn () => $this->photos->deleteDirectory($review->id));
        }, 3);
    }

    private function assertOwner(Review $review, Customer $customer): void
    {
        if ($review->customer_id !== $customer->id) {
            throw new ReviewException(__('reviews.errors.not_found'), 404);
        }
    }

    private function assertContent(ReviewData $data): void
    {
        $text = ReviewText::clean($data->body);

        if ($data->rating < 1 || $data->rating > 5 || mb_strlen((string) $text) > ReviewText::MAX_LENGTH) {
            throw new ReviewException(__('reviews.errors.invalid'));
        }

        if ($this->settings->text_required && mb_strlen((string) $text) < self::TEXT_MIN) {
            throw new ReviewException(__('reviews.errors.text_required', ['min' => self::TEXT_MIN]));
        }
    }

    /**
     * @return list<string> every key of the person
     */
    private function assertNotReviewed(Product $product, ReviewAuthor $author): array
    {
        $keys = [$author->key];

        // A guest who confirmed the address of an account that already reviewed the product is the same person.
        if ($author->customer === null && $author->email !== null) {
            $owner = Customer::query()->where('email', EmailNormalizer::normalize($author->email) ?? $author->email)->value('id');

            if ($owner !== null) {
                $keys[] = ReviewKeys::customer((int) $owner);
            }
        }

        if ($author->customer !== null && ($email = ReviewKeys::email($author->customer->email)) !== null) {
            $keys[] = $email;
        }

        if (Review::query()->where('product_id', $product->id)->whereIn('author_key', $keys)->exists()) {
            throw new ReviewException(__('reviews.errors.already'), 409);
        }

        return $keys;
    }

    /** RV-09: the one resubmission after a removed decision is used. */
    private function assertResubmittable(?bool $used): void
    {
        if ($used === true) {
            throw new ReviewException(__('reviews.errors.no_resubmission'), 403);
        }
    }

    /** RV-08: 3 reviews an hour and 10 a day for an author, 20 a day for an address. */
    private function assertLimits(string $key, string $ip): void
    {
        $limits = [
            ['review:ip-day:'.ClientIpKey::of($ip), self::PER_IP_DAY, 86400],
            ['review:author-hour:'.$key, self::PER_AUTHOR_HOUR, 3600],
            ['review:author-day:'.$key, self::PER_AUTHOR_DAY, 86400],
        ];

        foreach ($limits as [$limit, $max, $decay]) {
            if (AtomicRateLimiter::hit($limit, $decay) > $max) {
                throw new ReviewException(__('reviews.errors.throttled'), 429);
            }
        }
    }

    private function purchase(Product $product, ReviewAuthor $author): ?OrderItem
    {
        return match (true) {
            $author->order !== null => $this->purchases->ofOrder($author->order, $product->id)
                ?? ($author->customer === null ? null : $this->purchases->ofCustomer($author->customer, $product->id)),
            $author->customer !== null => $this->purchases->ofCustomer($author->customer, $product->id),
            $author->email !== null => $this->purchases->ofEmail($author->email, $product->id),
            default => null,
        };
    }

    private function log(Review $review, ReviewAction $action): void
    {
        ReviewEvent::query()->create(['review_id' => $review->id, 'action' => $action]);
    }
}
