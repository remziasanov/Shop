<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Enums\ReviewPublishMode;
use App\Enums\ReviewStatus;
use App\Models\Review;
use App\Models\ReviewPhoto;
use App\Services\System\Cleanup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    Mail::fake();
    Storage::fake('public');
    $this->product = sellable();
    $customer = signInCustomer($this, makeCustomer());
    boughtOrder($this->product, $customer);
});

function sendPhotos(object $test, array $photos): TestResponse
{
    return $test->post(route('reviews.store', $test->product->slug), reviewBody(['photos' => $photos]));
}

/** A JPEG with an EXIF block carrying a marker. */
function jpegWithExif(): UploadedFile
{
    $image = imagecreatetruecolor(1600, 800);
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();
    $payload = "Exif\0\0".'GPSMARKER';
    $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

    return UploadedFile::fake()->createWithContent('gps.jpg', substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
}

it('ignores photos while they are off (RV-07)', function (): void {
    reviewsOn();
    sendPhotos($this, [UploadedFile::fake()->image('a.jpg', 100, 100)])->assertSessionHasNoErrors();
    expect(ReviewPhoto::query()->count())->toBe(0)->and(Storage::disk('public')->allFiles('reviews'))->toBe([]);
});

it('re-encodes photos without metadata into 1200 px and 240 px files with random names (RV-07)', function (): void {
    reviewsOn(['photos_enabled' => true]);
    sendPhotos($this, [jpegWithExif()])->assertSessionHasNoErrors();

    $photo = ReviewPhoto::query()->sole();
    $disk = Storage::disk('public');
    expect($photo->width)->toBe(1200)->and($photo->height)->toBe(600)
        ->and($photo->path)->toMatch('~^reviews/'.$photo->review_id.'/[0-9a-f]{32}\.(webp|jpg)$~')
        ->and($disk->get($photo->path))->not->toContain('GPSMARKER', 'Exif')
        ->and(getimagesizefromstring($disk->get($photo->thumb_path))[0])->toBe(240)
        ->and(Review::query()->sole()->status)->toBe(ReviewStatus::Pending);
});

it('sends a review with photos to the queue in the instant mode unless switched off (RV-10)', function (bool $queue, ReviewStatus $status): void {
    reviewsOn(['photos_enabled' => true, 'publish_mode' => ReviewPublishMode::Instant, 'photos_need_moderation' => $queue]);
    sendPhotos($this, [UploadedFile::fake()->image('a.png', 100, 100)]);
    expect(Review::query()->sole()->status)->toBe($status);
})->with([[true, ReviewStatus::Pending], [false, ReviewStatus::Published]]);

it('rejects a photo over 12 megapixels by its header, before decoding it (RV-07)', function (): void {
    reviewsOn(['photos_enabled' => true]);
    // A PNG header only: 5000 × 4000 declared, nothing to decode.
    $header = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 5000, 4000)."\x08\x02\x00\x00\x00".pack('N', 0);
    $big = UploadedFile::fake()->createWithContent('big.png', $header);

    sendPhotos($this, [$big])->assertSessionHasErrors([
        'review' => __('reviews.errors.photo', ['file' => 'big.png', 'error' => 'файл отклонён: не больше 13 мегапикселей']),
    ]);
    expect(Review::query()->count())->toBe(0)->and(Storage::disk('public')->allFiles('reviews'))->toBe([]);

    sendPhotos($this, [UploadedFile::fake()->image('ok.png', 4032, 3024)])->assertSessionHasNoErrors();
    expect(ReviewPhoto::query()->count())->toBe(1);
});

it('refuses wrong types, big files, too many pixels and more than three (RV-07)', function (): void {
    reviewsOn(['photos_enabled' => true]);

    // A real upload object: the type is read from the content, whatever the name says.
    $script = tempnam(sys_get_temp_dir(), 'rv');
    file_put_contents($script, '<?php echo 1;');
    sendPhotos($this, [new UploadedFile($script, 'a.jpg', 'image/jpeg', null, true)])->assertSessionHasErrors('photos.0');
    sendPhotos($this, [UploadedFile::fake()->image('a.gif', 10, 10)])->assertSessionHasErrors('photos.0');
    sendPhotos($this, [UploadedFile::fake()->image('a.jpg', 10, 10)->size(6000)])->assertSessionHasErrors('photos.0');
    sendPhotos($this, [UploadedFile::fake()->image('a.png', 5100, 5000)])->assertSessionHasErrors('review');
    sendPhotos($this, array_fill(0, 4, UploadedFile::fake()->image('a.jpg', 10, 10)))->assertSessionHasErrors('photos');
    expect(Review::query()->count())->toBe(0)->and(Storage::disk('public')->allFiles('reviews'))->toBe([]);
});

it('keeps nothing when one of the files cannot be processed and names it (RV-07)', function (): void {
    reviewsOn(['photos_enabled' => true]);
    // A valid header with a damaged body passes the form rules and fails in the decoder.
    $source = UploadedFile::fake()->image('x.png', 50, 50);
    $broken = UploadedFile::fake()->createWithContent('broken.png', substr((string) file_get_contents($source->getPathname()), 0, 40));

    sendPhotos($this, [UploadedFile::fake()->image('good.jpg', 100, 100), $broken])->assertSessionHasErrors([
        'review' => __('reviews.errors.photo', ['file' => 'broken.png', 'error' => __('catalog.errors.image_corrupt')]),
    ]);
    expect(Review::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles('reviews'))->toBe([]);
});

it('adds and removes photos on an edit and drops the folder with the review (RV-07, RV-09)', function (): void {
    reviewsOn(['photos_enabled' => true]);
    sendPhotos($this, [UploadedFile::fake()->image('a.jpg', 100, 100), UploadedFile::fake()->image('b.jpg', 100, 100)]);
    $review = Review::query()->sole();
    $first = $review->photos->first();

    $this->post(route('customer.reviews.update', $review->id), ['rating' => 5, 'remove_photos' => [$first->id], 'photos' => [UploadedFile::fake()->image('c.jpg', 100, 100)]])
        ->assertSessionHasNoErrors();
    expect($review->photos()->count())->toBe(2);
    Storage::disk('public')->assertMissing($first->path);

    $this->post(route('customer.reviews.update', $review->id), ['rating' => 5, 'photos' => [UploadedFile::fake()->image('d.jpg', 9, 9), UploadedFile::fake()->image('e.jpg', 9, 9)]])
        ->assertSessionHasErrors('review');

    $this->post(route('customer.reviews.destroy', $review->id));
    expect(Storage::disk('public')->allFiles('reviews'))->toBe([]);
});

it('removes folders without a review after a day (NF-91)', function (): void {
    Storage::disk('public')->put('reviews/999/a.webp', 'x');
    app(Cleanup::class)->run(microtime(true) + 30);
    Storage::disk('public')->assertExists('reviews/999/a.webp');

    touch(Storage::disk('public')->path('reviews/999/a.webp'), now()->subDays(2)->getTimestamp());
    app(Cleanup::class)->run(microtime(true) + 30);
    Storage::disk('public')->assertMissing('reviews/999/a.webp');
});
