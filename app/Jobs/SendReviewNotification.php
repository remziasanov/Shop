<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\DeliversTelegramMessages;
use App\Mail\NewReviewShopMail;
use App\Models\Review;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Notifications\Messages\ReviewMessage;
use App\Services\Notifications\TelegramNotifier;
use App\Settings\ReviewSettings;
use App\Support\PiiMask;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * RV-24: one notification of the shop about a review — one e-mail to one address, or one message to the work chat.
 */
class SendReviewNotification implements ShouldBeUnique, ShouldQueue
{
    use DeliversTelegramMessages;
    use Queueable;

    public const MAIL = 'mail';

    public const TELEGRAM = 'telegram';

    public int $maxExceptions = 3;

    public int $timeout = 30;

    public int $uniqueFor = 3600;

    /** `$stamp` tells the events of one review apart (created, returned by the author). */
    public function __construct(
        public readonly int $reviewId,
        public readonly string $kind,
        public readonly ?string $to = null,
        public readonly int $stamp = 0,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function uniqueId(): string
    {
        return implode(':', ['review', $this->reviewId, $this->kind, $this->to ?? '', $this->stamp]);
    }

    public function handle(ReviewSettings $settings, TelegramNotifier $telegram): void
    {
        $review = Review::query()->with('product')->find($this->reviewId);

        if ($review === null || ! $settings->enabled) {
            return;
        }

        if ($this->kind === self::TELEGRAM) {
            $this->deliverTelegram(fn () => $telegram->send((new ReviewMessage)->render($review)));

            return;
        }

        if (filled($this->to)) {
            Mail::to($this->to)->send(new NewReviewShopMail($review));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Review notification failed', [
            'review_id' => $this->reviewId,
            'kind' => $this->kind,
            'to' => PiiMask::email($this->to),
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
