<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/home.php';

use App\Enums\CheckStatus;
use App\Models\BlogPost;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Product;
use App\Services\Collections\CollectionImages;
use App\Services\Content\ContentRunner;
use App\Services\Media\ImageProcessor;
use App\Services\System\EnvironmentChecker;
use App\Services\System\OrphanImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Cache::flush();
    Storage::fake('public');
    Storage::fake('local');
});

afterEach(function (): void {
    @unlink(app(ContentRunner::class)->runPath());
});

function oldFile(string $path, string $disk = 'public', int $hours = 30): string
{
    Storage::disk($disk)->put($path, 'x');
    touch(Storage::disk($disk)->path($path), now()->subHours($hours)->getTimestamp());

    return $path;
}

/** A name the shop writes: a fixed UUID made of one letter. */
function uid(string $letter): string
{
    return str_repeat($letter, 8).'-'.str_repeat($letter, 4).'-4'.str_repeat($letter, 3).'-a'.str_repeat($letter, 3).'-'.str_repeat($letter, 12);
}

it('deletes only the shop\'s own images that nothing refers to and that are older than a day (BL-25)', function (): void {
    $image = fn (string $id): array => ['large' => oldFile("home/{$id}-1600.webp"), 'small' => oldFile("home/{$id}-800.webp"), 'width' => 1600, 'height' => 600];
    $banner = fn (string $id): array => [homeBlock('banner', ['image' => $image($id)])];

    storeHomeBlocks($banner(uid('1')));
    Page::factory()->create(['blocks' => $banner(uid('2')), 'content' => '<p><img src="/storage/'.oldFile('home/'.uid('3').'.webp').'"></p>']);
    Category::factory()->create(['blocks_top' => $banner(uid('4')), 'blocks_bottom' => [homeBlock('html', ['html' => '<img src="https://shop.test/storage/'.oldFile('home/'.uid('5').'-large.webp').'">'])]]);
    // Percent-encoded and upper-case mentions count as well.
    Product::factory()->create(['description' => '<img src="/storage/home%2F'.strtoupper(uid('6')).'%2Ejpg">']);
    oldFile('home/'.uid('6').'.jpg');
    BlogPost::factory()->create(['status' => 'draft', 'blocks' => $banner(uid('7')), 'cover_path' => 'blog/'.uid('8').'.webp']);
    Collection::factory()->create(['is_active' => false, 'blocks_top' => $banner(uid('9')), 'image_path' => oldFile('collections/'.uid('a').'-800.webp')]);
    oldFile('collections/'.uid('a').'-1600.webp');

    foreach ([1600, 800, 480] as $width) {
        oldFile('blog/'.uid('8')."-{$width}.webp");
    }

    // Files put by hand are never touched, referenced or not.
    foreach (['home/баннер.jpg', 'home/promo banner.jpg', 'home/logo(1).png', 'home/My Photo.JPG', 'home/noext', 'home/.gitignore', 'home/foreign.webp', 'blog/foto.jpg', 'collections/'.uid('b').'.webp'] as $foreign) {
        oldFile($foreign);
    }

    Page::factory()->create(['content' => '<img src="/storage/home/баннер.jpg">']);

    $kept = Storage::disk('public')->allFiles();
    $orphans = [oldFile('home/'.uid('c').'-800.webp'), oldFile('blog/'.uid('c').'-480.webp'), oldFile('collections/'.uid('c').'-1600.jpg')];
    $young = oldFile('home/'.uid('d').'-800.webp', hours: 23);

    $this->artisan('shop:cleanup')->expectsOutputToContain('Удалено неиспользуемых изображений блога, подборок и блоков: 3')->assertSuccessful();

    expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing([...$kept, $young]);

    foreach ($orphans as $path) {
        Storage::disk('public')->assertMissing($path);
    }
});

it('deletes the orphans of every writer of the shop (BL-25)', function (): void {
    $upload = UploadedFile::fake()->image('a.jpg', 1800, 900); // removed with the object
    Storage::disk('local')->put('tmp/home-images/a.jpg', (string) file_get_contents($upload->getPathname()));
    $source = Storage::disk('local')->path('tmp/home-images/a.jpg');
    $processor = app(ImageProcessor::class);
    $banner = $processor->processBannerImage($source);
    $cover = $processor->processBlogImage($source);
    $written = [];
    $copy = app(CollectionImages::class)->copyBlocks([['image' => $banner]], $written);
    $files = Storage::disk('public')->allFiles();

    $this->travel(2)->days();

    expect(app(OrphanImages::class)->purge(microtime(true) + 30))->toBe(count($files))
        ->and(count($files))->toBe(2 + 3 + 2)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('keeps a file referred to with HTML entities or percent escapes only (BL-25)', function (): void {
    $references = [
        'a' => fn (string $uuid): string => str_replace('-', '&#45;', $uuid),
        'b' => fn (string $uuid): string => str_replace('-', '%2D', $uuid),
        'c' => fn (string $uuid): string => str_replace('-', '%2d', $uuid),
    ];
    $files = [];

    foreach ($references as $letter => $write) {
        $files[$letter] = oldFile('home/'.uid($letter).'-800.webp');
        Page::factory()->create(['content' => '<img src="/storage/home/'.$write(uid($letter)).'&#45;800.webp">', 'blocks' => null]);
    }

    expect(app(OrphanImages::class)->purge(microtime(true) + 30))->toBe(0);
    Storage::disk('public')->assertExists(array_values($files));
});

it('keeps a file referred to in a JSON column only, percent escapes in either case (BL-25)', function (string $dash): void {
    $file = oldFile('home/'.uid('e').'-800.webp');
    $path = str_replace('-', $dash, uid('e').'-800.webp');
    $page = Page::factory()->create();
    // Nothing else in the row may let the query pick it up.
    DB::table('pages')->where('id', $page->id)->update(['content' => null, 'blocks' => json_encode([['type' => 'text', 'data' => ['content' => '<img src="/storage/home/'.$path.'">']]])]);

    expect(app(OrphanImages::class)->purge(microtime(true) + 30))->toBe(0);
    Storage::disk('public')->assertExists($file);
})->with(['%2d', '%2D']);

it('deletes nothing when the time has run out (BL-25)', function (): void {
    oldFile('home/'.uid('1').'-800.webp');

    expect(app(OrphanImages::class)->purge(microtime(true) - 1))->toBe(0);
    Storage::disk('public')->assertExists('home/'.uid('1').'-800.webp');
});

it('removes abandoned block uploads after a day (BL-25)', function (): void {
    oldFile('tmp/home-images/staryy.jpg', 'local');
    oldFile('tmp/home-images/noviy.jpg', 'local', 1);

    $this->artisan('shop:cleanup')->assertSuccessful();

    Storage::disk('local')->assertMissing('tmp/home-images/staryy.jpg');
    Storage::disk('local')->assertExists('tmp/home-images/noviy.jpg');
});

it('reports the blog, the collections and the last shop:content run (NF-103)', function (): void {
    $check = fn (string $key) => collect(app(EnvironmentChecker::class)->run())->firstWhere('key', $key);

    foreach (['blog', 'collections', 'content_run'] as $key) {
        expect($check($key)->value)->toBe('выключен');
    }

    enableBlog();
    colEnable();
    article();
    article(['published_at' => now()->addDay()]);
    colRules(['new_days' => 3]);
    colRules(['new_days' => 3], ['ends_at' => now()->subDay()]);

    expect($check('blog')->value)->toBe('включён, опубликовано статей: 1, запланировано: 1')
        ->and($check('collections')->value)->toBe('включены, действующих: 1')
        ->and($check('content_run')->status)->toBe(CheckStatus::Warning);

    $this->artisan('shop:content')->assertSuccessful();

    expect($check('content_run')->status)->toBe(CheckStatus::Ok);

    $this->travel(2)->hours();
    expect($check('content_run')->status)->toBe(CheckStatus::Warning);
});
