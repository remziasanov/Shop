<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewOnAccountDeletion;
use App\Enums\ReviewStatus;
use App\Models\Customer;
use App\Models\Review;
use App\Models\ReviewPhoto;
use App\Models\ReviewRequestOptout;
use App\Services\Catalog\CatalogVersion;
use App\Settings\ReviewSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * RV-29: the reviews of a deleted account — its own and the guest ones of its contacts — are deleted or left without a
 * name, by the setting; its refusals of reminders go. Runs inside the transaction of CustomerAnonymizer, whatever the
 * switch of the feature says.
 */
final class ReviewAccountErasure
{
    public function __construct(
        private readonly ReviewSettings $settings,
        private readonly ReviewRatings $ratings,
        private readonly ReviewPhotos $photos,
        private readonly ReviewMarks $marks,
    ) {}

    public function erase(Customer $customer, string $email, ?string $phone): void
    {
        // Only a contact the account proved is its own: anyone can type another person's number or address.
        $emailKey = $customer->hasVerifiedEmail() ? ReviewKeys::email($email) : null;
        $phoneKey = $customer->phone_verified_at !== null ? ReviewKeys::phone($phone) : null;
        $telegram = $customer->telegramAccount;
        $refusals = array_values(array_filter([
            $emailKey,
            $phoneKey,
            $telegram === null ? null : ReviewKeys::telegram($telegram->telegram_user_id),
        ]));

        if ($refusals !== []) {
            ReviewRequestOptout::query()->whereIn('email_key', $refusals)->delete();
        }

        $keys = array_values(array_filter([ReviewKeys::customer($customer), $emailKey, $phoneKey]));
        $this->marks->forget($keys);
        $reviews = Review::query()
            ->where(fn ($query) => $query->where('customer_id', $customer->id)->orWhereIn('author_key', $keys))
            ->get();

        if ($reviews->isEmpty()) {
            return;
        }

        $productIds = $reviews->pluck('product_id')->unique()->sort()->values();

        foreach ($productIds as $productId) {
            $this->ratings->lock((int) $productId);
        }

        $published = $reviews->contains(fn (Review $review): bool => $review->status === ReviewStatus::Published);

        foreach ($reviews as $review) {
            $reviewId = $review->id;

            if ($this->settings->on_account_deletion === ReviewOnAccountDeletion::Delete) {
                $review->delete();
                DB::afterCommit(fn () => $this->photos->deleteDirectory($reviewId));

                continue;
            }

            ReviewPhoto::query()->where('review_id', $reviewId)->delete();
            $review->forceFill([
                'author_name' => __('reviews.anonymous'),
                'customer_id' => null,
                'order_id' => null,
                'author_key' => 'x:'.Str::uuid(),
                'notify_email' => null,
            ])->save();
            DB::afterCommit(fn () => $this->photos->deleteDirectory($reviewId));
        }

        foreach ($productIds as $productId) {
            $this->ratings->refresh((int) $productId);
        }

        if ($published) {
            DB::afterCommit(fn () => CatalogVersion::bump());
        }
    }
}
