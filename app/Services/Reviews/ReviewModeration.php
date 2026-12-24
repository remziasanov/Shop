<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\AuditAction;
use App\Enums\ReviewAction;
use App\Enums\ReviewStatus;
use App\Exceptions\ReviewException;
use App\Models\Review;
use App\Models\ReviewEvent;
use App\Models\ReviewPhoto;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\ReviewSettings;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * RV-13, RV-14: what the staff does with a review. Every change is a transaction conditioned on the status the staff
 * member saw, so two people never process one review twice. Rating, text, name and the purchase mark are never
 * changed here. Nothing of the text goes to the journals.
 */
final class ReviewModeration
{
    public const BULK_LIMIT = 100;

    public const COMMENT_MAX = 300;

    /** The width of `reviews.reject_reason`. */
    public const REASON_MAX = 190;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly ReviewSettings $settings,
        private readonly ReviewRatings $ratings,
        private readonly ReviewPhotos $photos,
        private readonly ReviewNotifications $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /** «Опубликовать»: a waiting or a rejected review. */
    public function publish(Review $review, User $actor, bool $bump = true): void
    {
        $this->assertCan($actor, 'reviews.moderate');
        $this->transition($review, $actor, [ReviewStatus::Pending, ReviewStatus::Rejected], ReviewStatus::Published, ReviewAction::Published, AuditAction::ReviewPublished, bump: $bump);
    }

    /** «Вернуть»: a hidden review goes back to the storefront. */
    public function restore(Review $review, User $actor): void
    {
        $this->assertCan($actor, 'reviews.moderate');
        $this->transition($review, $actor, [ReviewStatus::Hidden], ReviewStatus::Published, ReviewAction::Restored, AuditAction::ReviewRestored);
    }

    public function reject(Review $review, User $actor, string $reason, ?string $comment = null, bool $bump = true): void
    {
        $this->assertCan($actor, 'reviews.moderate');
        [$reason, $comment] = $this->reason($reason, $comment);
        $this->transition($review, $actor, [ReviewStatus::Pending], ReviewStatus::Rejected, ReviewAction::Rejected, AuditAction::ReviewRejected, $reason, $comment, $bump);
    }

    /** «Скрыть»: a published review is taken off the storefront. */
    public function hide(Review $review, User $actor, string $reason, ?string $comment = null): void
    {
        $this->assertCan($actor, 'reviews.moderate');
        [$reason, $comment] = $this->reason($reason, $comment);
        $this->transition($review, $actor, [ReviewStatus::Published], ReviewStatus::Hidden, ReviewAction::Hidden, AuditAction::ReviewHidden, $reason, $comment);
    }

    /**
     * Up to 100 reviews; the ones processed meanwhile are skipped, the catalog version moves once.
     *
     * @param  iterable<Review>  $reviews
     * @return int reviews changed
     */
    public function bulkPublish(iterable $reviews, User $actor): int
    {
        return $this->bulk($reviews, $actor, fn (Review $review) => $this->publish($review, $actor, false));
    }

    /**
     * @param  iterable<Review>  $reviews
     */
    public function bulkReject(iterable $reviews, User $actor, string $reason, ?string $comment = null): int
    {
        return $this->bulk($reviews, $actor, fn (Review $review) => $this->reject($review, $actor, $reason, $comment, false));
    }

    /**
     * RV-14: one reply per review; the date of the reply is the date of its last change; a change does not notify
     * again. `$publish`: «Ответить и опубликовать», both steps in one transaction and both rights.
     */
    public function reply(Review $review, User $actor, string $text, bool $publish = false): void
    {
        $this->assertCan($actor, 'reviews.reply');

        if ($publish) {
            $this->assertCan($actor, 'reviews.moderate');
        }

        $text = ReviewText::clean($text);

        if ($text === null || mb_strlen($text) > ReviewText::MAX_LENGTH) {
            throw new ReviewException(__('reviews.errors.reply_invalid'));
        }

        DB::transaction(function () use ($review, $actor, $text, $publish): void {
            $this->ratings->lock($review->product_id);
            $locked = Review::query()->whereKey($review->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw new ReviewException(__('reviews.errors.processed'), 409);
            }

            $first = $locked->reply === null;
            $locked->forceFill(['reply' => $text, 'replied_by_user_id' => $actor->id, 'replied_at' => now()])->save();
            $this->log($locked, $actor, ReviewAction::Replied, AuditAction::ReviewReplied);

            if ($publish) {
                // The publication tells the author; the reply is told there as well.
                $this->transition($review, $actor, [ReviewStatus::Pending, ReviewStatus::Rejected], ReviewStatus::Published, ReviewAction::Published, AuditAction::ReviewPublished);
            } elseif ($locked->status === ReviewStatus::Published) {
                DB::afterCommit(fn () => CatalogVersion::bump());

                if ($first) {
                    $this->notifications->author($locked, ReviewNotifications::REPLY);
                }
            }
        }, 3);

        $review->refresh();
    }

    public function removeReply(Review $review, User $actor): void
    {
        $this->assertCan($actor, 'reviews.reply');

        DB::transaction(function () use ($review, $actor): void {
            $this->ratings->lock($review->product_id);
            $locked = Review::query()->whereKey($review->id)->lockForUpdate()->first();

            if ($locked === null || $locked->reply === null) {
                return;
            }

            $locked->forceFill(['reply' => null, 'replied_by_user_id' => null, 'replied_at' => null])->save();
            $this->log($locked, $actor, ReviewAction::ReplyRemoved, AuditAction::ReviewReplyRemoved);

            if ($locked->status === ReviewStatus::Published) {
                DB::afterCommit(fn () => CatalogVersion::bump());
            }
        }, 3);

        $review->refresh();
    }

    /** «Удалить фото», one at a time. */
    public function deletePhoto(Review $review, ReviewPhoto $photo, User $actor): void
    {
        $this->assertCan($actor, 'reviews.moderate');

        if ($photo->review_id !== $review->id) {
            throw new ReviewException(__('reviews.errors.not_found'), 404);
        }

        DB::transaction(function () use ($review, $photo, $actor): void {
            $photo->delete();
            $this->log($review, $actor, ReviewAction::PhotoRemoved, AuditAction::ReviewPhotoRemoved);

            if ($review->status === ReviewStatus::Published) {
                DB::afterCommit(fn () => CatalogVersion::bump());
            }

            DB::afterCommit(fn () => $this->photos->deletePaths([$photo]));
        });
    }

    /** «Удалить отзыв», a right of its own. */
    public function delete(Review $review, User $actor): void
    {
        $this->assertCan($actor, 'reviews.delete');

        DB::transaction(function () use ($review, $actor): void {
            $this->ratings->lock($review->product_id);
            $locked = Review::query()->whereKey($review->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw new ReviewException(__('reviews.errors.processed'), 409);
            }

            $published = $locked->status === ReviewStatus::Published;
            $this->audit->record(AuditAction::ReviewDeleted, $actor, $locked, ['product_id' => $locked->product_id]);
            $locked->delete();

            if ($published) {
                $this->ratings->refresh($review->product_id);
                DB::afterCommit(fn () => CatalogVersion::bump());
            }

            DB::afterCommit(fn () => $this->photos->deleteDirectory($review->id));
        }, 3);
    }

    /**
     * @param  list<ReviewStatus>  $from  statuses the action applies to
     */
    private function transition(Review $review, User $actor, array $from, ReviewStatus $to, ReviewAction $action, AuditAction $audit, ?string $reason = null, ?string $comment = null, bool $bump = true): void
    {
        $seen = $review->status;

        if (! in_array($seen, $from, true)) {
            throw new ReviewException(__('reviews.errors.processed'), 409);
        }

        DB::transaction(function () use ($review, $actor, $seen, $to, $action, $audit, $reason, $comment, $bump): void {
            $this->ratings->lock($review->product_id);

            $values = [
                'status' => $to->value,
                'moderated_by_user_id' => $actor->id,
                'moderated_at' => now(),
                'reject_reason' => $reason,
                'reject_comment' => $comment,
            ];
            $first = $to === ReviewStatus::Published && $review->published_at === null;

            if ($first) {
                $values['published_at'] = now();
            }

            if (Review::query()->whereKey($review->id)->where('status', $seen->value)->update($values) !== 1) {
                throw new ReviewException(__('reviews.errors.processed'), 409);
            }

            $fresh = Review::query()->findOrFail($review->id);

            if ($seen === ReviewStatus::Published || $to === ReviewStatus::Published) {
                $this->ratings->refresh($fresh->product_id);

                if ($bump) {
                    DB::afterCommit(fn () => CatalogVersion::bump());
                }
            }

            $this->log($fresh, $actor, $action, $audit, $reason);

            if ($to === ReviewStatus::Rejected || $to === ReviewStatus::Hidden) {
                $this->notifications->author($fresh, ReviewNotifications::REJECTED);
            } elseif ($action === ReviewAction::Published) {
                $this->notifications->author($fresh, ReviewNotifications::PUBLISHED);

                if ($first && $fresh->reply !== null) {
                    $this->notifications->author($fresh, ReviewNotifications::REPLY);
                }
            }
        }, 3);

        $review->refresh();
    }

    /**
     * @param  iterable<Review>  $reviews
     * @param  Closure(Review): void  $each
     */
    private function bulk(iterable $reviews, User $actor, Closure $each): int
    {
        $this->assertCan($actor, 'reviews.moderate');
        $list = collect($reviews)->values();

        if ($list->count() > self::BULK_LIMIT) {
            throw new ReviewException(__('reviews.errors.bulk_limit', ['max' => self::BULK_LIMIT]));
        }

        $done = 0;
        $touched = false;

        foreach ($list as $review) {
            try {
                $each($review);
                $done++;
                $touched = $touched || $review->isPublished();
            } catch (ReviewException) {
                // Processed by someone else or not applicable to this status: skipped.
            }
        }

        if ($touched) {
            CatalogVersion::bump();
        }

        return $done;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function reason(string $reason, ?string $comment): array
    {
        if (! in_array($reason, $this->settings->reject_reasons, true)) {
            throw new ReviewException(__('reviews.errors.reason'));
        }

        if (mb_strlen($reason) > self::REASON_MAX) {
            throw new ReviewException(__('reviews.errors.reason_long', ['max' => self::REASON_MAX]));
        }

        $comment = ReviewText::clean($comment);

        if ($comment !== null && mb_strlen($comment) > self::COMMENT_MAX) {
            throw new ReviewException(__('reviews.errors.comment_long', ['max' => self::COMMENT_MAX]));
        }

        return [$reason, $comment];
    }

    private function assertCan(User $actor, string $permission): void
    {
        if (! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }

    private function log(Review $review, User $actor, ReviewAction $action, AuditAction $audit, ?string $reason = null): void
    {
        ReviewEvent::query()->create(['review_id' => $review->id, 'user_id' => $actor->id, 'action' => $action, 'reason' => $reason]);
        $this->audit->record($audit, $actor, $review, ['product_id' => $review->product_id]);
    }
}
