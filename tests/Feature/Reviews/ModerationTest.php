<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Enums\AuditAction;
use App\Enums\ReviewAction;
use App\Enums\ReviewStatus;
use App\Exceptions\ReviewException;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Filament\Resources\Reviews\Pages\ViewReview;
use App\Models\AdminAuditEntry;
use App\Models\Review;
use App\Models\ReviewPhoto;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Reviews\ReviewModeration;
use App\Services\Reviews\ReviewRating;
use App\Services\Reviews\ReviewRatings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    reviewsOn();
    Mail::fake();
    $this->product = sellable();
    $this->admin = User::factory()->admin()->create();
    $this->moderation = app(ReviewModeration::class);
});

function pending(object $test, int $rating = 5): Review
{
    return Review::factory()->create(['product_id' => $test->product->id, 'rating' => $rating, 'body' => 'СЕКРЕТТЕКСТ']);
}

it('moves a review through every allowed transition and keeps the rating (RV-10, RV-13, RV-15)', function (): void {
    $review = pending($this, 4);
    $product = fn (): array => [$this->product->refresh()->reviews_count, $this->product->rating_sum];

    $this->moderation->publish($review, $this->admin);
    expect($review->status)->toBe(ReviewStatus::Published)->and($review->published_at)->not->toBeNull()->and($product())->toBe([1, 4]);

    $published = $review->published_at;
    $this->moderation->hide($review, $this->admin, 'Повтор', 'дубль');
    expect($review->status)->toBe(ReviewStatus::Hidden)->and($review->reject_reason)->toBe('Повтор')->and($product())->toBe([0, 0]);

    $this->travel(1)->day();
    $this->moderation->restore($review, $this->admin);
    expect($review->status)->toBe(ReviewStatus::Published)->and($review->reject_reason)->toBeNull()
        ->and($review->published_at->toDateTimeString())->toBe($published->toDateTimeString())->and($product())->toBe([1, 4]);

    $rejected = pending($this);
    $this->moderation->reject($rejected, $this->admin, 'Повтор');
    expect($rejected->status)->toBe(ReviewStatus::Rejected)->and($product())->toBe([1, 4]);
    $this->moderation->publish($rejected, $this->admin);
    expect($product())->toBe([2, 9]);

    expect($review->events()->pluck('action')->all())->toBe([ReviewAction::Published, ReviewAction::Hidden, ReviewAction::Restored])
        ->and(AdminAuditEntry::query()->where('action', AuditAction::ReviewHidden->value)->count())->toBe(1)
        ->and(AdminAuditEntry::query()->get()->toJson())->not->toContain('СЕКРЕТТЕКСТ');
});

it('refuses a transition that does not apply and a second processing (RV-13)', function (): void {
    $review = pending($this);
    $stale = Review::query()->findOrFail($review->id);
    $this->moderation->publish($review, $this->admin);

    expect(fn () => $this->moderation->publish($stale, $this->admin))->toThrow(ReviewException::class, __('reviews.errors.processed'))
        ->and(fn () => $this->moderation->reject($review, $this->admin, 'Повтор'))->toThrow(ReviewException::class)
        ->and(fn () => $this->moderation->restore($review, $this->admin))->toThrow(ReviewException::class)
        ->and(fn () => $this->moderation->hide($review, $this->admin, 'Моя причина'))->toThrow(ReviewException::class, __('reviews.errors.reason'))
        ->and(fn () => $this->moderation->hide($review, $this->admin, 'Повтор', str_repeat('а', 301)))->toThrow(ReviewException::class);
});

it('takes a reason of at most 190 characters (RV-13)', function (): void {
    $fits = str_repeat('п', 190);
    $long = str_repeat('п', 191);
    reviewsOn(['reject_reasons' => [$fits, $long]]);
    $moderation = app(ReviewModeration::class);
    $review = pending($this);

    expect(fn () => $moderation->reject($review, $this->admin, $long))->toThrow(ReviewException::class, __('reviews.errors.reason_long', ['max' => 190]));
    $moderation->reject($review, $this->admin, $fits);
    expect($review->reject_reason)->toBe($fits);

    Livewire::actingAs($this->admin)->test(ViewReview::class, ['record' => pending($this)->id])
        ->callAction('reject', ['reason' => $long])
        ->assertHasActionErrors(['reason']);

    $save = fn (array $data): array => Closure::bind(fn (): array => $this->mutateFormDataBeforeSave($data), new ManageReviewSettings, ManageReviewSettings::class)();
    expect(fn () => $save(['reject_reasons' => $long]))->toThrow(ValidationException::class)
        ->and($save(['reject_reasons' => $fits])['reject_reasons'])->toBe([$fits]);
});

it('checks the right of every action on the server (RV-13, NF-90)', function (array $rights, array $allowed): void {
    $user = staffWith(['dashboard.view', ...$rights]);
    $photoOwner = pending($this);
    $photo = ReviewPhoto::factory()->create(['review_id' => $photoOwner->id]);
    $actions = [
        'publish' => fn () => $this->moderation->publish(pending($this), $user),
        'reply' => fn () => $this->moderation->reply(pending($this), $user, 'Спасибо'),
        'photo' => fn () => $this->moderation->deletePhoto($photoOwner, $photo, $user),
        'delete' => fn () => $this->moderation->delete(pending($this), $user),
        'replyPublish' => fn () => $this->moderation->reply(pending($this), $user, 'Спасибо', true),
    ];

    foreach ($actions as $name => $action) {
        if (in_array($name, $allowed, true)) {
            $action();
        } else {
            expect($action)->toThrow(AuthorizationException::class);
        }
    }

    expect(true)->toBeTrue();
})->with([
    'view only' => [['reviews.view'], []],
    'moderate' => [['reviews.moderate'], ['publish', 'photo']],
    'reply' => [['reviews.reply'], ['reply']],
    'delete' => [['reviews.delete'], ['delete']],
    'manager' => [['reviews.moderate', 'reviews.reply'], ['publish', 'photo', 'reply', 'replyPublish']],
]);

it('bumps the catalog version once for a bulk action (RV-13, RV-21)', function (): void {
    $reviews = collect([pending($this), pending($this), pending($this)]);
    $stale = pending($this);
    Review::query()->whereKey($stale->id)->update(['status' => 'rejected']);
    $before = CatalogVersion::current();
    $bumps = 0;
    Event::listen(KeyWritten::class, function ($event) use (&$bumps): void {
        $bumps += $event->key === CatalogVersion::KEY ? 1 : 0;
    });

    expect($this->moderation->bulkPublish($reviews->push($stale), $this->admin))->toBe(3)
        ->and(CatalogVersion::current())->not->toBe($before)->and($bumps)->toBe(1)
        ->and($this->product->refresh()->reviews_count)->toBe(3)
        ->and(fn () => $this->moderation->bulkPublish(Review::factory()->count(101)->make(), $this->admin))->toThrow(ReviewException::class);
});

it('keeps one reply, shows its date and answers-and-publishes in one step (RV-14)', function (): void {
    $review = pending($this);
    $this->moderation->reply($review, $this->admin, 'Первый ответ', true);
    expect($review->status)->toBe(ReviewStatus::Published)->and($review->reply)->toBe('Первый ответ')->and($review->replied_by_user_id)->toBe($this->admin->id);

    $at = $review->replied_at;
    $this->travel(1)->hour();
    $this->moderation->reply($review, $this->admin, 'Исправленный ответ');
    expect($review->reply)->toBe('Исправленный ответ')->and($review->replied_at->gt($at))->toBeTrue();

    $this->moderation->removeReply($review, $this->admin);
    expect($review->reply)->toBeNull()->and(fn () => $this->moderation->reply($review, $this->admin, '  '))->toThrow(ReviewException::class);
});

it('deletes photos and reviews with their files (RV-13)', function (): void {
    Storage::fake('public');
    $review = pending($this);
    $photo = ReviewPhoto::factory()->create(['review_id' => $review->id, 'path' => 'reviews/'.$review->id.'/a.webp', 'thumb_path' => 'reviews/'.$review->id.'/b.webp']);
    Storage::disk('public')->put($photo->path, 'x');
    Storage::disk('public')->put($photo->thumb_path, 'x');
    Storage::disk('public')->put('reviews/'.$review->id.'/c.webp', 'x');

    $this->moderation->deletePhoto($review, $photo, $this->admin);
    Storage::disk('public')->assertMissing($photo->path);

    $this->moderation->publish($review, $this->admin);
    $this->moderation->delete($review, $this->admin);
    expect(Review::query()->count())->toBe(0)->and($this->product->refresh()->reviews_count)->toBe(0)
        ->and(Storage::disk('public')->allFiles('reviews'))->toBe([]);
});

it('rounds the average half up (RV-15)', function (int $sum, int $count, ?string $expected): void {
    expect(ReviewRating::format($sum, $count))->toBe($expected);
})->with([[17, 4, '4,3'], [424, 100, '4,2'], [425, 100, '4,3'], [5, 1, '5,0'], [0, 0, null]]);

it('writes the rating without touching the product (RV-15)', function (): void {
    $this->product->newQuery()->whereKey($this->product->id)->toBase()->update(['updated_at' => now()->subWeek()]);
    $before = $this->product->refresh()->updated_at;
    $indexNow = DB::table('indexnow_urls')->count();

    $this->moderation->publish(pending($this, 3), $this->admin);

    expect($this->product->refresh()->updated_at->equalTo($before))->toBeTrue()
        ->and(DB::table('indexnow_urls')->count())->toBe($indexNow)->and($this->product->rating_sum)->toBe(3);
});

it('recounts every product with shop:reviews --recount (RV-15)', function (): void {
    Review::factory()->published()->create(['product_id' => $this->product->id, 'rating' => 2]);
    Review::factory()->create(['product_id' => $this->product->id, 'rating' => 5]);
    $other = sellable();
    $other->newQuery()->whereKey($other->id)->toBase()->update(['reviews_count' => 9, 'rating_sum' => 9]);

    Artisan::call('shop:reviews', ['--recount' => true]);

    expect([$this->product->refresh()->reviews_count, $this->product->rating_sum])->toBe([1, 2])
        ->and($other->refresh()->reviews_count)->toBe(0)
        ->and(app(ReviewRatings::class))->not->toBeNull();
});
