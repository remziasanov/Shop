<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Enums\ReviewAction;
use App\Enums\ReviewAuthorMode;
use App\Enums\ReviewPublishMode;
use App\Enums\ReviewStatus;
use App\Exceptions\ReviewException;
use App\Models\Customer;
use App\Models\Review;
use App\Models\ReviewEvent;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Reviews\ReviewAuthor;
use App\Services\Reviews\ReviewData;
use App\Services\Reviews\ReviewModeration;
use App\Services\Reviews\ReviewRatings;
use App\Services\Reviews\ReviewScreening;
use App\Services\Reviews\ReviewService;
use App\Services\Reviews\ReviewText;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    Mail::fake();
    $this->product = sellable();
});

function buyer(object $test): Customer
{
    $customer = signInCustomer($test, makeCustomer(['name' => 'Анна Петрова Сергеевна']));
    boughtOrder($test->product, $customer);

    return $customer;
}

function send(object $test, array $overrides = []): TestResponse
{
    return $test->post(route('reviews.store', $test->product->slug), reviewBody($overrides));
}

it('saves a review as pending by default and publishes it at once in the instant mode (RV-06, RV-10)', function (): void {
    reviewsOn();
    buyer($this);
    send($this)->assertRedirect(route('product.show', $this->product->slug).'#reviews')->assertSessionHas('review_status', __('reviews.thanks.pending'));

    $review = Review::query()->sole();
    expect($review->status)->toBe(ReviewStatus::Pending)->and($review->author_name)->toBe('Анна П.')
        ->and($review->consent_at)->not->toBeNull()->and($review->events()->sole()->action)->toBe(ReviewAction::Created)
        ->and($this->product->refresh()->reviews_count)->toBe(0);

    $review->delete();
    reviewsOn(['publish_mode' => ReviewPublishMode::Instant]);
    send($this)->assertSessionHas('review_status', __('reviews.thanks.published'));
    expect(Review::query()->sole()->status)->toBe(ReviewStatus::Published)->and($this->product->refresh()->rating_sum)->toBe(5);
});

it('sends a flagged review to the queue even in the instant mode (RV-10, RV-11)', function (): void {
    reviewsOn(['publish_mode' => ReviewPublishMode::Instant, 'stop_words' => ['спам']]);
    buyer($this);
    send($this, ['body' => 'Это СПАМ, звоните +7 900 123-45-67 или www.example.com']);

    $review = Review::query()->sole();
    expect($review->status)->toBe(ReviewStatus::Pending)->and($review->flags)->toContain('stop_word', 'phone', 'link');
});

it('flags each rule of the check and nothing else (RV-11)', function (string $text, array $flags): void {
    expect(ReviewScreening::flags($text, null, ['ёлка']))->toEqualCanonicalizing($flags);
})->with([
    'clean' => ['Обычный отзыв про чайник, всё хорошо.', []],
    'url' => ['см. https://example.com', ['link']],
    'domain' => ['заходите на shop.ru', ['link']],
    'mail' => ['пишите a@b.cc', ['link']],
    'phone' => ['тел. 8 (900) 123 45 67', ['phone']],
    'short number' => ['куплено 12345 шт', []],
    'stop word, ё = е, borders' => ['Вот ЕЛКА стоит', ['stop_word']],
    'stop word inside a word' => ['елками не считается', []],
    'caps' => ['ЭТО ОЧЕНЬ ПЛОХОЙ ТОВАР, НЕ БЕРИТЕ', ['caps']],
    'short caps' => ['ОК!', []],
    'repeats' => ['ааааааа', ['repeats']],
]);

it('stores the text cleaned and prints it escaped (RV-06, RV-14, NF-93)', function (): void {
    expect(ReviewText::clean("  a\x07b\r\n\n\n\n\nc  "))->toBe("ab\n\nc");

    reviewsOn(['publish_mode' => ReviewPublishMode::Instant]);
    buyer($this);
    send($this, ['body' => '<script>alert(1)</script> "javascript:alert(2)"']);
    Review::query()->update(['status' => 'published', 'reply' => '<img src=x onerror=1>', 'replied_at' => now(), 'published_at' => now()]);
    $this->product->newQuery()->whereKey($this->product->id)->toBase()->update(['reviews_count' => 1, 'rating_sum' => 5]);

    $html = $this->get(route('product.show', $this->product->slug))->getContent();
    expect($html)->not->toContain('<script>alert(1)</script>', '<img src=x onerror=1>')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;', '&lt;img src=x onerror=1&gt;')
        // In JSON-LD the tags are unicode escapes.
        ->toContain('\u003Cscript\u003E');
});

it('ignores spoofed fields (RV-08)', function (): void {
    reviewsOn();
    $customer = buyer($this);
    send($this, ['status' => 'published', 'verified_purchase' => '0', 'author_name' => 'Директор', 'customer_id' => 999, 'product_id' => 999]);

    $review = Review::query()->sole();
    expect($review->status)->toBe(ReviewStatus::Pending)->and($review->verified_purchase)->toBeTrue()
        ->and($review->author_name)->toBe('Анна П.')->and($review->customer_id)->toBe($customer->id)->and($review->product_id)->toBe($this->product->id);
});

it('validates rating, consent and the required text (RV-06)', function (): void {
    reviewsOn(['text_required' => true]);
    buyer($this);

    send($this, ['rating' => 6])->assertSessionHasErrors('rating');
    send($this, ['consent' => null])->assertSessionHasErrors('consent');
    send($this, ['body' => 'мало'])->assertSessionHasErrors('body');
    send($this, ['body' => str_repeat('а', 2001)])->assertSessionHasErrors('body');
    expect(Review::query()->count())->toBe(0);
});

it('refuses the honeypot, a too fast form and more than five submits a minute (RV-08)', function (): void {
    reviewsOn();
    buyer($this);

    send($this, ['website' => 'x'])->assertSessionHasErrors('review');
    send($this, ['form_token' => formToken(0)])->assertSessionHasErrors('review');
    expect(Review::query()->count())->toBe(0);
    $this->travel(2)->minutes();

    send($this)->assertSessionHasNoErrors();

    for ($i = 0; $i < 4; $i++) {
        send($this);
    }

    send($this)->assertStatus(429);
});

it('limits the reviews of one author an hour (RV-08)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::Customers]);
    signInCustomer($this, makeCustomer());
    $statuses = [];

    foreach (range(1, 4) as $i) {
        $product = sellable();
        $statuses[] = $this->post(route('reviews.store', $product->slug), reviewBody())->getStatusCode();
    }

    expect($statuses)->toBe([302, 302, 302, 429])->and(Review::query()->count())->toBe(3);
});

it('keeps one review per product and author, also on a double submit (RV-09)', function (): void {
    reviewsOn();
    $customer = buyer($this);
    send($this);
    send($this)->assertSessionHas('review_status', __('reviews.errors.already'));
    expect(Review::query()->count())->toBe(1);

    $service = app(ReviewService::class);
    expect(fn () => $service->create($this->product, ReviewAuthor::customer($customer), new ReviewData(4, null), '127.0.0.1'))
        ->toThrow(ReviewException::class);
});

it('lets the author edit within the window and while pending, then only delete (RV-09)', function (): void {
    reviewsOn(['publish_mode' => ReviewPublishMode::Instant]);
    buyer($this);
    send($this);
    $review = Review::query()->sole();

    $this->post(route('customer.reviews.update', $review->id), ['rating' => 3, 'body' => 'Поправил отзыв.'])->assertRedirect()->assertSessionHasNoErrors();
    expect($review->refresh()->rating)->toBe(3)->and($review->status)->toBe(ReviewStatus::Published)
        ->and($this->product->refresh()->rating_sum)->toBe(3);

    $this->travel(61)->minutes();
    $this->post(route('customer.reviews.update', $review->id), ['rating' => 1, 'body' => 'Поздно'])->assertSessionHasErrors('review');
    expect($review->refresh()->rating)->toBe(3);

    $this->post(route('customer.reviews.destroy', $review->id))->assertRedirect();
    expect(Review::query()->count())->toBe(0)->and($this->product->refresh()->reviews_count)->toBe(0);
});

it('returns a published review to moderation on an edit in the moderated mode (RV-09)', function (): void {
    reviewsOn();
    buyer($this);
    send($this);
    $review = Review::query()->sole();
    $review->forceFill(['status' => ReviewStatus::Published, 'published_at' => now()])->save();
    app(ReviewRatings::class)->refresh($this->product->id);

    $this->post(route('customer.reviews.update', $review->id), ['rating' => 2, 'body' => 'Передумал.'])->assertSessionHasNoErrors();
    expect($review->refresh()->status)->toBe(ReviewStatus::Pending)->and($this->product->refresh()->reviews_count)->toBe(0);
});

it('lets a rejected review be sent again once (RV-09)', function (): void {
    reviewsOn(['edit_window_minutes' => 0]);
    buyer($this);
    send($this);
    $review = Review::query()->sole();
    $review->forceFill(['status' => ReviewStatus::Rejected, 'reject_reason' => 'Повтор'])->save();

    $this->post(route('customer.reviews.update', $review->id), ['rating' => 4, 'body' => 'Исправил.'])->assertSessionHasNoErrors();
    expect($review->refresh()->status)->toBe(ReviewStatus::Pending)->and($review->resubmitted)->toBeTrue();

    $review->forceFill(['status' => ReviewStatus::Rejected])->save();
    $this->post(route('customer.reviews.update', $review->id), ['rating' => 4, 'body' => 'Ещё раз.'])->assertSessionHasErrors('review');
});

it('answers 404 for a review of someone else (RV-22, NF-93)', function (): void {
    reviewsOn();
    $other = Review::factory()->create(['customer_id' => makeCustomer()->id]);
    signInCustomer($this, makeCustomer());

    $this->post(route('customer.reviews.update', $other->id), ['rating' => 1])->assertNotFound();
    $this->post(route('customer.reviews.destroy', $other->id))->assertNotFound();
    expect($other->refresh()->rating)->toBe($other->rating);
});

it('keeps a moderation decision when the author deletes and writes again, in every mode (RV-09)', function (ReviewPublishMode $mode, string $decision): void {
    reviewsOn(['publish_mode' => $mode]);
    buyer($this);
    $admin = User::factory()->admin()->create();
    send($this);
    $review = Review::query()->sole();
    $moderation = app(ReviewModeration::class);

    if ($decision === 'hidden') {
        $review->status === ReviewStatus::Published ?: $moderation->publish($review, $admin);
        $moderation->hide($review, $admin, 'Повтор');
    } else {
        $review->forceFill(['status' => ReviewStatus::Rejected])->save();
        app(ReviewRatings::class)->refresh($this->product->id);
    }

    $delete = fn () => $this->post(route('customer.reviews.destroy', Review::query()->sole()->id))->assertRedirect();
    $delete();
    $this->travel(2)->minutes();

    // The one resubmission: to the queue, and no edit after another rejection.
    send($this)->assertSessionHas('review_status', __('reviews.thanks.pending'));
    $again = Review::query()->sole();
    expect($again->status)->toBe(ReviewStatus::Pending)->and($again->resubmitted)->toBeTrue()
        ->and($this->product->refresh()->reviews_count)->toBe(0);

    $delete();
    $this->travel(2)->minutes();
    send($this)->assertSessionHasErrors(['review' => __('reviews.errors.no_resubmission')]);
    expect(Review::query()->count())->toBe(0);
})->with([ReviewPublishMode::Instant, ReviewPublishMode::Moderated])->with(['hidden', 'rejected']);

it('keeps no mark when the author deletes an untouched review (RV-09)', function (): void {
    reviewsOn(['publish_mode' => ReviewPublishMode::Instant]);
    buyer($this);
    send($this);
    $this->post(route('customer.reviews.destroy', Review::query()->sole()->id));
    send($this)->assertSessionHas('review_status', __('reviews.thanks.published'));

    expect(DB::table('review_marks')->count())->toBe(0);
});

it('checks the shown name of an account like the text (RV-11)', function (): void {
    reviewsOn(['publish_mode' => ReviewPublishMode::Instant]);
    $customer = signInCustomer($this, makeCustomer(['name' => 'kazino-site.ru Заходи']));
    boughtOrder($this->product, $customer);
    send($this);

    $review = Review::query()->sole();
    expect($review->status)->toBe(ReviewStatus::Pending)->and($review->flags)->toContain('link');
});

it('leaves nothing behind when saving fails half way (RV-07, RV-09)', function (): void {
    reviewsOn(['photos_enabled' => true]);
    Storage::fake('public');
    Queue::fake();
    $customer = buyer($this);
    ReviewEvent::creating(function (): void {
        throw new RuntimeException('boom');
    });

    $create = fn () => app(ReviewService::class)->create($this->product, ReviewAuthor::customer($customer), new ReviewData(5, 'Текст', [UploadedFile::fake()->image('a.jpg', 50, 50)]), '127.0.0.1');

    expect($create)->toThrow(RuntimeException::class)
        ->and(Review::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles('reviews'))->toBe([])
        ->and(Storage::disk('public')->directories('reviews'))->toBe([]);
    Queue::assertNothingPushed();
});

it('limits the edits of the cabinet like the new reviews (RV-08)', function (): void {
    reviewsOn();
    buyer($this);
    send($this);
    $id = Review::query()->sole()->id;
    $edit = fn () => $this->post(route('customer.reviews.update', $id), ['rating' => 4, 'body' => 'Ещё раз']);
    $this->travel(2)->minutes();

    foreach (range(1, 5) as $i) {
        $edit()->assertRedirect();
    }

    $edit()->assertStatus(429);
});

it('lets an author write again after deleting an approved resubmission (RV-09)', function (string $path): void {
    reviewsOn();
    buyer($this);
    $admin = User::factory()->admin()->create();
    $moderation = app(ReviewModeration::class);
    send($this);
    $review = Review::query()->sole();
    $moderation->reject($review, $admin, 'Повтор');

    if ($path === 'edit') {
        $this->post(route('customer.reviews.update', $review->id), ['rating' => 4, 'body' => 'Исправил'])->assertSessionHasNoErrors();
    } else {
        $this->post(route('customer.reviews.destroy', $review->id));
        $this->travel(2)->minutes();
        send($this);
    }

    $moderation->publish(Review::query()->sole(), $admin);
    $this->post(route('customer.reviews.destroy', Review::query()->sole()->id));
    $this->travel(2)->hours();

    expect(DB::table('review_marks')->count())->toBe(0);
    send($this)->assertSessionHasNoErrors();
    expect(Review::query()->sole()->resubmitted)->toBeFalse();
})->with(['edit', 'delete and write again']);

it('keeps the photos of a saved review when something fails after the commit (RV-07)', function (): void {
    reviewsOn(['photos_enabled' => true, 'publish_mode' => ReviewPublishMode::Instant, 'photos_need_moderation' => false]);
    Storage::fake('public');
    $customer = buyer($this);
    CatalogVersion::current();
    Event::listen(KeyWritten::class, function (KeyWritten $event): void {
        if ($event->key === CatalogVersion::KEY) {
            throw new RuntimeException('cache down');
        }
    });

    $create = fn () => app(ReviewService::class)->create($this->product, ReviewAuthor::customer($customer), new ReviewData(5, 'Текст', [UploadedFile::fake()->image('a.jpg', 50, 50)]), '127.0.0.1');

    expect($create)->toThrow(RuntimeException::class, 'cache down');
    Storage::disk('public')->assertExists(Review::query()->sole()->photos()->sole()->path);
});

it('leaves no folder behind for a refused file (RV-07)', function (): void {
    reviewsOn(['photos_enabled' => true]);
    Storage::fake('public');
    $customer = buyer($this);
    $files = [UploadedFile::fake()->image('a.jpg', 50, 50), UploadedFile::fake()->createWithContent('b.jpg', 'not an image')];

    expect(fn () => app(ReviewService::class)->create($this->product, ReviewAuthor::customer($customer), new ReviewData(5, 'Текст', $files), '127.0.0.1'))
        ->toThrow(ReviewException::class)
        ->and(Storage::disk('public')->directories('reviews'))->toBe([]);
});
