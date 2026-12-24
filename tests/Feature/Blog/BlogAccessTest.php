<?php

declare(strict_types=1);

use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use App\Filament\Resources\Blog\BlogRubrics\BlogRubricResource;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Redirect;
use App\Models\User;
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
    expect(app(ContentSettings::class)->blog_enabled)->toBeFalse();

    foreach (['/blog', '/blog/statya', '/blog/rubric/rubrika', '/blog/rss.xml'] as $url) {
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
    $post->update(['slug' => 'novyi']);
    $rubric->update(['slug' => 'novaya']);

    $this->get('/blog/staryi')->assertRedirect('/blog/novyi')->assertStatus(301);
    $this->get('/blog/rubric/staraya')->assertStatus(301);
    expect(Redirect::query()->count())->toBe(2);
});
