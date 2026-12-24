<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';
require_once __DIR__.'/../../Support/notifications.php';
require_once __DIR__.'/../../Support/telegram.php';

use App\Enums\CustomerNotificationType;
use App\Enums\ReviewPublishMode;
use App\Jobs\SendReviewNotification;
use App\Mail\NewReviewShopMail;
use App\Mail\ReviewAuthorMail;
use App\Models\CustomerNotification;
use App\Models\Review;
use App\Models\User;
use App\Services\Notifications\Messages\ReviewMessage;
use App\Services\Reviews\ReviewModeration;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    reviewsOn();
    notif();
    $this->product = sellable(['name' => 'Чайник <b>']);
    $this->customer = makeCustomer(['name' => 'Анна Петрова', 'email' => 'anna@example.com']);
    boughtOrder($this->product, $this->customer);
});

function submit(object $test): void
{
    signInCustomer($test, $test->customer);
    $test->post(route('reviews.store', $test->product->slug), reviewBody(['body' => 'Текст отзыва']))->assertSessionHasNoErrors();
}

it('tells the shop about a new review by mail and Telegram, one job each (RV-24)', function (bool $telegram): void {
    Queue::fake();
    reviewsOn(['notify_shop_telegram' => $telegram]);
    submit($this);

    Queue::assertPushed(SendReviewNotification::class, $telegram ? 2 : 1);
})->with([true, false]);

it('sends nothing to the shop when switched off or when published at once and only pending are wanted (RV-24)', function (array $settings, int $jobs): void {
    Queue::fake();
    reviewsOn($settings);
    submit($this);

    Queue::assertPushed(SendReviewNotification::class, $jobs);
})->with([
    [['notify_shop_mail' => false], 0],
    [['publish_mode' => ReviewPublishMode::Instant], 0],
    [['publish_mode' => ReviewPublishMode::Instant, 'notify_only_pending' => false], 1],
]);

it('shows no contact of the author in the message and mail to the shop (RV-24, RV-29)', function (): void {
    Mail::fake();
    submit($this);
    Mail::assertSent(NewReviewShopMail::class, 1);
    $review = Review::query()->sole();
    $text = (new ReviewMessage)->render($review->load('product'));
    $mail = (new NewReviewShopMail($review))->render();

    expect($text)->toContain('Чайник &lt;b&gt;', 'Текст отзыва', 'Оценка: 5 из 5', '/admin/reviews/'.$review->id)
        ->not->toContain('Анна', 'anna@example.com')
        ->and($mail)->not->toContain('Анна', 'anna@example.com');
});

it('tells the author about publication, rejection, hiding and the first reply only (RV-25)', function (): void {
    Mail::fake();
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $moderation = app(ReviewModeration::class);
    $review = Review::factory()->create(['product_id' => $this->product->id, 'customer_id' => $this->customer->id]);

    $moderation->publish($review, $admin);
    $moderation->reply($review, $admin, 'Спасибо');
    $moderation->reply($review, $admin, 'Спасибо ещё раз');
    $moderation->hide($review, $admin, 'Повтор');

    expect(CustomerNotification::query()->orderBy('id')->pluck('type')->map(fn ($t) => $t->value ?? $t)->all())->toBe([
        CustomerNotificationType::ReviewPublished->value, CustomerNotificationType::ReviewReply->value, CustomerNotificationType::ReviewRejected->value,
    ]);
    Mail::assertQueued(ReviewAuthorMail::class, 3);
});

it('follows each switch of the author events (RV-25)', function (): void {
    Mail::fake();
    reviewsOn(['notify_author_published' => false, 'notify_author_rejected' => false, 'notify_author_reply' => false]);
    $admin = User::factory()->admin()->create();
    $review = Review::factory()->create(['customer_id' => $this->customer->id]);
    app(ReviewModeration::class)->publish($review, $admin);
    app(ReviewModeration::class)->reply($review, $admin, 'Ок');
    app(ReviewModeration::class)->hide($review, $admin, 'Повтор');

    Mail::assertNothingQueued();
    expect(CustomerNotification::query()->count())->toBe(0);
});

it('mails a guest only, at the confirmed address (RV-25)', function (): void {
    Mail::fake();
    $admin = User::factory()->admin()->create();
    $with = Review::factory()->create();
    $with->forceFill(['notify_email' => 'guest@example.com'])->save();
    app(ReviewModeration::class)->publish($with, $admin);
    app(ReviewModeration::class)->publish(Review::factory()->create(), $admin);

    Mail::assertQueued(ReviewAuthorMail::class, 1);
    Mail::assertQueued(ReviewAuthorMail::class, fn (ReviewAuthorMail $mail): bool => $mail->hasTo('guest@example.com'));
});

it('renders the author mail with the reason and the reply escaped (RV-25)', function (): void {
    $review = Review::factory()->create(['reject_reason' => 'Повтор', 'reply' => '[x](https://evil.test)']);

    expect((new ReviewAuthorMail($review->id, 'rejected'))->render())->toContain('Повтор')
        ->and((new ReviewAuthorMail($review->id, 'reply'))->render())->not->toContain('href="https://evil.test"');
});
