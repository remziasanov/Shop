<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Enums\ReviewNameFormat;
use App\Enums\ReviewOnAccountDeletion;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Models\Review;
use App\Models\ReviewPhoto;
use App\Models\ReviewRequestOptout;
use App\Models\User;
use App\Services\Content\DefaultPageTemplates;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Reviews\ReviewAuthorName;
use App\Services\Reviews\ReviewKeys;
use App\Services\Reviews\ReviewLinker;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    reviewsOn();
    Storage::fake('public');
});

it('builds the display name only from the first word and an initial (RV-29)', function (string $name, ReviewNameFormat $format, string $expected): void {
    expect(ReviewAuthorName::display($name, $format))->toBe($expected);
})->with([
    ['Анна Петрова', ReviewNameFormat::Initial, 'Анна П.'],
    ['Анна Петрова Ивановна', ReviewNameFormat::FirstName, 'Анна'],
    ['Анна', ReviewNameFormat::Initial, 'Анна'],
    ['anna@example.com Петрова', ReviewNameFormat::Initial, 'Петрова'],
    ['', ReviewNameFormat::Initial, 'Покупатель'],
    [str_repeat('а', 60).' Б', ReviewNameFormat::Initial, str_repeat('а', 37).' Б.'],
]);

it('deletes the reviews, photos and refusals of an anonymized account by default (RV-29)', function (): void {
    $customer = makeCustomer(['email' => 'anna@example.com']);
    $product = sellable();
    $own = publishedReview($product, 5, ['customer_id' => $customer->id, 'author_key' => 'c:'.$customer->id]);
    $guest = Review::factory()->create(['author_key' => ReviewKeys::email('anna@example.com')]);
    $other = publishedReview($product, 3);
    ReviewPhoto::factory()->create(['review_id' => $own->id]);
    Storage::disk('public')->put('reviews/'.$own->id.'/a.webp', 'x');
    ReviewRequestOptout::factory()->create(['email_key' => ReviewKeys::email('anna@example.com')]);

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(Review::query()->pluck('id')->all())->toBe([$other->id])
        ->and(ReviewPhoto::query()->count())->toBe(0)->and(ReviewRequestOptout::query()->count())->toBe(0)
        ->and([$product->refresh()->reviews_count, $product->rating_sum])->toBe([1, 3]);
    Storage::disk('public')->assertMissing('reviews/'.$own->id.'/a.webp');
});

it('keeps rating and text without the name when set so (RV-29)', function (): void {
    reviewsOn(['on_account_deletion' => ReviewOnAccountDeletion::Anonymize]);
    $customer = makeCustomer();
    $product = sellable();
    $review = publishedReview($product, 4, ['customer_id' => $customer->id, 'author_key' => 'c:'.$customer->id, 'author_name' => 'Анна П.', 'body' => 'Текст', 'reply' => 'Ответ']);
    ReviewPhoto::factory()->create(['review_id' => $review->id]);
    Storage::disk('public')->put('reviews/'.$review->id.'/a.webp', 'x');

    app(CustomerAnonymizer::class)->anonymize($customer);

    $review->refresh();
    expect($review->author_name)->toBe('Покупатель')->and($review->customer_id)->toBeNull()->and($review->order_id)->toBeNull()
        ->and($review->author_key)->toStartWith('x:')->and($review->body)->toBe('Текст')->and($review->reply)->toBe('Ответ')
        ->and($review->photos()->count())->toBe(0)->and($product->refresh()->rating_sum)->toBe(4)
        ->and($customer->refresh()->review_requests)->toBeNull();
    Storage::disk('public')->assertMissing('reviews/'.$review->id.'/a.webp');
});

it('moves guest reviews of a confirmed address to the account, unless it reviewed the product (RV-05)', function (): void {
    $customer = makeCustomer(['email' => 'anna@example.com']);
    $key = ReviewKeys::email('anna@example.com');
    $free = Review::factory()->create(['author_key' => $key]);
    $taken = sellable();
    Review::factory()->create(['product_id' => $taken->id, 'author_key' => 'c:'.$customer->id, 'customer_id' => $customer->id]);
    $kept = Review::factory()->create(['product_id' => $taken->id, 'author_key' => $key]);

    expect(app(ReviewLinker::class)->link($customer))->toBe(1)
        ->and($free->refresh()->customer_id)->toBe($customer->id)->and($free->author_key)->toBe('c:'.$customer->id)
        ->and($kept->refresh()->customer_id)->toBeNull()
        ->and(app(ReviewLinker::class)->link(makeCustomer(['email_verified_at' => null])))->toBe(0);
});

it('writes the reviews paragraph into the privacy template and shows it on the settings page (RV-29)', function (): void {
    $privacy = collect(DefaultPageTemplates::all())->firstWhere('slug', DefaultPageTemplates::PRIVACY_SLUG)['content'];

    expect($privacy)->toContain('5.8. Отзывы о товарах', '5.9. Напоминание оценить покупку')
        ->and(__('reviews.privacy.policy_paragraph'))->toContain('Проверить у юриста');

    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ManageReviewSettings::class)->assertFormSet(['policy_paragraph' => __('reviews.privacy.policy_paragraph')])
        ->call('save')->assertHasNoFormErrors();
});

it('leaves the guest reviews of an unproved phone or e-mail alone (RV-29)', function (): void {
    $customer = makeCustomer(['email' => 'typed@example.com', 'email_verified_at' => null, 'phone' => '+79001234567', 'phone_verified_at' => null]);
    $byPhone = Review::factory()->create(['author_key' => ReviewKeys::phone('+79001234567')]);
    $byEmail = Review::factory()->create(['author_key' => ReviewKeys::email('typed@example.com')]);
    ReviewRequestOptout::factory()->create(['email_key' => ReviewKeys::email('typed@example.com')]);

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(Review::query()->pluck('id')->all())->toEqualCanonicalizing([$byPhone->id, $byEmail->id])
        ->and(ReviewRequestOptout::query()->count())->toBe(1);
});

it('takes the guest reviews of a confirmed phone with the account (RV-29)', function (): void {
    $customer = makeCustomer(['phone' => '+79001234567', 'phone_verified_at' => now()]);
    Review::factory()->create(['author_key' => ReviewKeys::phone('+79001234567')]);

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(Review::query()->count())->toBe(0);
});
