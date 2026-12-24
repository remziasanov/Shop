<?php

declare(strict_types=1);

use App\Enums\BlogPostStatus;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use App\Filament\Resources\Blog\BlogRubrics\BlogRubricResource;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Redirect;
use App\Models\User;
use App\Services\Blog\BlogPostSaver;
use App\Services\Blog\BlogPublisher;
use App\Settings\ContentSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/blog.php';

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-12-24 12:00:00');
});

it('is off after an update: every address is 404, no blog table is read and the admin has no blog (BL-01, NF-97)', function (): void {
    article(['slug' => 'statya']);
    BlogRubric::factory()->create(['slug' => 'rubrika']);
    // Former addresses of both: no 301 while the blog is off.
    Redirect::query()->create(['from_path' => '/blog/staraya-statya', 'to_path' => '/blog/statya']);
    Redirect::query()->create(['from_path' => '/blog/rubric/staraya', 'to_path' => '/blog/rubric/rubrika']);
    expect(app(ContentSettings::class)->blog_enabled)->toBeFalse();

    foreach (['/blog', '/blog/statya', '/blog/rubric/rubrika', '/blog/rss.xml', '/blog/staraya-statya', '/blog/rubric/staraya'] as $url) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertNotFound();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();
        expect($queries)->not->toContain('blog_');
    }

    $this->get('/')->assertOk()->assertDontSee('href="/blog', false);

    $this->actingAs(User::factory()->admin()->create());
    expect(BlogPostResource::canAccess())->toBeFalse()->and(BlogRubricResource::canAccess())->toBeFalse();
    $this->get(BlogPostResource::getUrl())->assertForbidden();
});

it('answers 404 for the list and the feed until there is a visible article (BL-01)', function (): void {
    enableBlog();
    BlogPost::factory()->create();
    BlogPost::factory()->published(now()->addDay())->create();

    $this->get('/blog')->assertNotFound();
    $this->get('/blog/rss.xml')->assertNotFound();

    article(['title' => 'Первая статья']);
    Cache::flush();

    $this->get('/blog')->assertOk()->assertSee('Первая статья');
    $this->get('/blog/rss.xml')->assertOk();
});

it('shows published articles whose time has come, to the second (BL-03)', function (): void {
    enableBlog();
    article(['slug' => 'seichas', 'published_at' => now()]);
    article(['slug' => 'pozzhe', 'title' => 'Будущая', 'published_at' => now()->addMinute()]);
    BlogPost::factory()->create(['slug' => 'chernovik']);

    $this->get('/blog/seichas')->assertOk();
    $this->get('/blog/pozzhe')->assertNotFound();
    $this->get('/blog/chernovik')->assertNotFound();
    $this->get('/blog')->assertOk()->assertDontSee('Будущая');

    Carbon::setTestNow(now()->addMinute());
    $this->get('/blog/pozzhe')->assertOk();
});

it('shows a draft or a scheduled article to staff with blog.view only, not indexed and not cached (BL-10)', function (): void {
    enableBlog();
    $draft = BlogPost::factory()->create(['slug' => 'chernovik', 'content' => '<p>Старый текст</p>', 'blocks' => [['type' => 'text', 'data' => ['content' => '<p>Старый блок</p>']]]]);

    $this->actingAs(staffWith(['dashboard.view']))->get('/blog/chernovik')->assertNotFound();

    $this->actingAs(staffWith(['dashboard.view', 'blog.view']));
    $response = $this->get('/blog/chernovik')->assertOk()
        ->assertSee('Черновик — виден только сотрудникам')
        ->assertSee('<meta name="robots" content="noindex,nofollow">', false)
        ->assertDontSee('BlogPosting');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    $draft->update(['blocks' => [['type' => 'text', 'data' => ['content' => '<p>Новый блок</p>']]]]);
    $this->get('/blog/chernovik')->assertSee('Новый блок');
});

it('redirects from the old address after a slug change (BL-02, BL-05)', function (): void {
    enableBlog();
    $post = article(['slug' => 'staryi']);
    $rubric = BlogRubric::factory()->create(['slug' => 'staraya']);
    article(['rubric_id' => $rubric->id]);
    $post->update(['slug' => 'novyi']);
    $rubric->update(['slug' => 'novaya']);

    $this->get('/blog/staryi')->assertRedirect('/blog/novyi')->assertStatus(301);
    $this->get('/blog/rubric/staraya')->assertStatus(301);
    expect(Redirect::query()->count())->toBe(2);
});

it('keeps the 301 of a published article when a draft takes its former slug (BL-02, NF-101)', function (): void {
    enableBlog();
    $post = article(['slug' => 'staryi']);
    $post->update(['slug' => 'novyi']);
    $admin = User::factory()->admin()->create();
    $saver = app(BlogPostSaver::class);

    // A draft created with the former slug, then renamed away from it and back to it.
    $draft = $saver->save(null, ['title' => 'D', 'slug' => 'staryi'], $admin);
    expect($draft->slug)->toBe('staryi');
    $this->get('/blog/staryi')->assertStatus(301)->assertRedirect('/blog/novyi');

    $saver->save($draft, ['slug' => 'drugoi'], $admin);
    $this->get('/blog/staryi')->assertStatus(301)->assertRedirect('/blog/novyi');

    $saver->save($draft, ['slug' => 'staryi'], $admin);
    $this->get('/blog/staryi')->assertStatus(301)->assertRedirect('/blog/novyi');

    // Publishing it gives the address to the new article.
    app(BlogPublisher::class)->publish($draft, $admin);
    $this->get('/blog/staryi')->assertOk();
});

it('lets an unpublished article take back its own former slug without a loop (BL-02)', function (): void {
    enableBlog();
    $post = article(['slug' => 'a']);
    $post->update(['slug' => 'b']);
    $post->forceFill(['status' => BlogPostStatus::Draft])->save();
    $post->update(['slug' => 'a']);

    expect(Redirect::query()->get(['from_path', 'to_path'])->toArray())->toBe([['from_path' => '/blog/b', 'to_path' => '/blog/a']]);
});

it('serves a blog redirect only when the viewer may open its target (NF-101)', function (): void {
    enableBlog();
    $draft = BlogPost::factory()->create(['slug' => 'staryi']);
    $draft->update(['slug' => 'sekretnyi']);
    $scheduled = article(['slug' => 'b', 'published_at' => now()->addDay()]);
    $scheduled->update(['slug' => 'c']);
    $rubric = BlogRubric::factory()->create(['slug' => 'r']);
    $rubric->update(['slug' => 'r2']);

    $this->get('/blog/staryi')->assertNotFound();
    $this->get('/blog/b')->assertNotFound();
    $this->get('/blog/rubric/r')->assertNotFound();
    expect(Redirect::query()->count())->toBe(3);

    Carbon::setTestNow(now()->addDay());
    $this->get('/blog/b')->assertStatus(301)->assertRedirect('/blog/c');

    $this->actingAs(staffWith(['dashboard.view', 'blog.view']))->get('/blog/staryi')->assertStatus(301)->assertRedirect('/blog/sekretnyi');
});
