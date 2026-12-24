<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\CustomerNotificationType;
use App\Enums\ReviewStatus;
use App\Jobs\SendReviewNotification;
use App\Mail\ReviewAuthorMail;
use App\Models\Customer;
use App\Models\Review;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Notifications\JobFanOut;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Settings\NotificationSettings;
use App\Settings\ReviewSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * RV-24, RV-25: who is told about a review. Everything runs after the surrounding transaction and a failure never
 * reaches the person who acted.
 */
final class ReviewNotifications
{
    public const PUBLISHED = 'published';

    public const REJECTED = 'rejected';

    public const REPLY = 'reply';

    public function __construct(
        private readonly ReviewSettings $settings,
        private readonly NotificationSettings $mail,
        private readonly TelegramNotifier $telegram,
    ) {}

    /** RV-24: a new review, or one its author sent back to moderation. */
    public function staff(Review $review): void
    {
        $this->afterCommit(function () use ($review): void {
            if (! $this->settings->enabled || ($review->status === ReviewStatus::Published && $this->settings->notify_only_pending)) {
                return;
            }

            $stamp = (int) ($review->edited_at ?? $review->created_at)?->getTimestamp();
            $jobs = [];

            if ($this->settings->notify_shop_mail) {
                foreach (array_unique(array_filter($this->mail->notify_emails)) as $email) {
                    $jobs[] = new SendReviewNotification($review->id, SendReviewNotification::MAIL, $email, $stamp);
                }
            }

            if ($this->settings->notify_shop_telegram && $this->telegram->isEnabled()) {
                $jobs[] = new SendReviewNotification($review->id, SendReviewNotification::TELEGRAM, null, $stamp);
            }

            JobFanOut::dispatch($jobs);
        });
    }

    /**
     * RV-25: «published», «rejected» (also a hidden review) and «the shop replied».
     */
    public function author(Review $review, string $event): void
    {
        $this->afterCommit(function () use ($review, $event): void {
            $enabled = match ($event) {
                self::PUBLISHED => $this->settings->notify_author_published,
                self::REJECTED => $this->settings->notify_author_rejected,
                default => $this->settings->notify_author_reply,
            };

            if (! $this->settings->enabled || ! $enabled) {
                return;
            }

            $review->loadMissing('product');
            $customer = $review->customer_id === null ? null : Customer::query()->find($review->customer_id);

            if ($customer !== null) {
                if ($customer->anonymized_at !== null || $customer->is_blocked) {
                    return;
                }

                $this->guard(fn () => $this->cabinet($review, $customer, $event));
                $this->guard(fn () => $this->telegramMessage($review, $customer, $event));
                $this->guard(fn () => Mail::to($customer->email)->queue(new ReviewAuthorMail($review->id, $event)));

                return;
            }

            // A guest: an e-mail to the confirmed address only; a guest who confirmed a phone only gets nothing.
            if (filled($review->notify_email)) {
                $this->guard(fn () => Mail::to((string) $review->notify_email)->queue(new ReviewAuthorMail($review->id, $event)));
            }
        });
    }

    private function cabinet(Review $review, Customer $customer, string $event): void
    {
        $type = match ($event) {
            self::PUBLISHED => CustomerNotificationType::ReviewPublished,
            self::REJECTED => CustomerNotificationType::ReviewRejected,
            default => CustomerNotificationType::ReviewReply,
        };
        $name = (string) $review->product->name;
        $body = __('reviews.notify.'.$event.'.body', ['product' => $name]);

        if ($event === self::REJECTED && filled($review->reject_reason)) {
            $body .= ' '.__('reviews.notify.reason', ['reason' => $review->reject_reason]);
        }

        app(CustomerNotificationService::class)->notify(
            $customer,
            $type,
            __('reviews.notify.'.$event.'.title'),
            $body,
            route('product.show', $review->product->slug, false).'#reviews',
            'review:'.$event.':'.$review->id.':'.($review->moderated_at?->getTimestamp() ?? 0),
        );
    }

    private function telegramMessage(Review $review, Customer $customer, string $event): void
    {
        $notifier = app(CustomerTelegramNotifier::class);

        if ($event === self::REPLY) {
            $notifier->reviewReply($review, $customer);

            return;
        }

        $notifier->reviewStatus($review, $customer, $event === self::PUBLISHED);
    }

    private function afterCommit(\Closure $callback): void
    {
        DB::afterCommit(fn () => $this->guard($callback));
    }

    private function guard(\Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
