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
use App\Services\Content\ContentRunner;
use App\Services\System\EnvironmentChecker;
use Illuminate\Support\Facades\Cache;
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

it('deletes only images that nothing refers to and that are older than a day (BL-25)', function (): void {
    $image = fn (string $name): array => ['large' => oldFile("home/{$name}-1600.webp"), 'small' => oldFile("home/{$name}-800.webp"), 'width' => 1600, 'height' => 600];
    $banner = fn (string $name): array => [homeBlock('banner', ['image' => $image($name)])];

    storeHomeBlocks($banner('glavnaya'));
    Page::factory()->create(['blocks' => $banner('stranica'), 'content' => '<p><img src="/storage/'.oldFile('home/v-tekste.webp').'"></p>']);
    Category::factory()->create(['blocks_top' => $banner('kategoriya-verh'), 'blocks_bottom' => [homeBlock('html', ['html' => '<img src="https://shop.test/storage/'.oldFile('home/v-html.webp').'">'])]]);
    Product::factory()->create(['description' => '<img src="/storage/'.oldFile('home/v-tovare.webp').'">']);
    BlogPost::factory()->create(['blocks' => $banner('statya'), 'cover_path' => 'blog/c.webp']);
    Collection::factory()->create(['blocks_top' => $banner('podborka'), 'image_path' => oldFile('collections/k-800.webp')]);
    oldFile('collections/k-1600.webp');

    foreach ([1600, 800, 480] as $width) {
        oldFile("blog/c-{$width}.webp");
    }

    $kept = Storage::disk('public')->allFiles();
    $orphans = [oldFile('home/lishniy.webp'), oldFile('blog/lishniy-800.webp'), oldFile('collections/lishniy-800.webp')];
    $young = oldFile('home/noviy.webp', hours: 1);

    $this->artisan('shop:cleanup')->expectsOutputToContain('Удалено неиспользуемых изображений блога, подборок и блоков: 3')->assertSuccessful();

    expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing([...$kept, $young]);

    foreach ($orphans as $path) {
        Storage::disk('public')->assertMissing($path);
    }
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
