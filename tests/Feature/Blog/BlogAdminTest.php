<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\BlogPostStatus;
use App\Enums\SystemRole;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use App\Filament\Resources\Blog\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Resources\Blog\BlogPosts\Pages\EditBlogPost;
use App\Filament\Resources\Blog\BlogPosts\Pages\ListBlogPosts;
use App\Filament\Resources\Blog\BlogRubrics\Pages\CreateBlogRubric;
use App\Filament\Resources\Blog\BlogRubrics\Pages\ListBlogRubrics;
use App\Models\AdminAuditEntry;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\User;
use App\Services\Blog\BlogPostSaver;
use App\Services\Blog\BlogPublisher;
use App\Services\Home\HomeImages;
use App\Services\Users\PermissionRegistry;
use App\Services\Users\PermissionService;
use Filament\Forms\Components\RichEditor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/home.php';

beforeEach(function (): void {
    Cache::flush();
    Storage::fake('public');
    Storage::fake('local');
    Carbon::setTestNow('2026-12-24 12:00:00');
    enableBlog();
});

function blogAdmin(): User
{
    return User::factory()->admin()->create();
}

function blogAuthor(): User
{
    return staffWith(['dashboard.view', 'blog.view', 'blog.create', 'blog.update', 'blog.delete']);
}

it('creates an article with a cover processed into three variants and blocks (BL-02, BL-04, BL-22)', function (): void {
    $this->actingAs(blogAdmin());

    Livewire::test(CreateBlogPost::class)
        ->fillForm(['title' => 'Как выбрать кроссовки', 'content' => '<p>Текст</p>', 'status' => 'published', 'blocks' => []])
        ->set('data.new_cover', [UploadedFile::fake()->image('c.jpg', 2000, 1000)])
        ->call('create')
        ->assertHasNoFormErrors();

    $post = BlogPost::query()->sole();
    expect($post->slug)->toBe('kak-vybrat-krossovki')
        ->and($post->status)->toBe(BlogPostStatus::Published)
        ->and($post->published_at->toDateTimeString())->toBe('2026-12-24 12:00:00')
        ->and($post->announced_at)->not->toBeNull()
        ->and($post->cover_width)->toBe(1600)->and($post->cover_height)->toBe(800);

    foreach ($post->coverFiles() as $file) {
        Storage::disk('public')->assertExists($file);
    }

    expect(getimagesizefromstring(Storage::disk('public')->get($post->coverFile(480)))[0])->toBe(480);
});

it('rejects SVG covers and paths outside the temporary directory, and never takes a cover path from the request (BL-04)', function (): void {
    $admin = blogAdmin();
    Storage::disk('local')->put('tmp/home-images/x.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    Storage::disk('public')->put('blog/other-800.webp', 'keep');
    $saver = app(BlogPostSaver::class);

    foreach (['tmp/home-images/x.svg', '../.env', 'blog/other-800.webp'] as $path) {
        expect(fn () => $saver->save(null, ['title' => 'A', 'new_cover' => $path], $admin))->toThrow(ValidationException::class);
    }

    $post = $saver->save(null, ['title' => 'B', 'cover_path' => 'blog/other.webp'], $admin);
    expect($post->cover_path)->toBeNull();
    Storage::disk('public')->assertExists('blog/other-800.webp');
});

it('replaces and removes a cover, deleting the old files (BL-04)', function (): void {
    $admin = blogAdmin();
    $saver = app(BlogPostSaver::class);
    $post = $saver->save(null, ['title' => 'A', 'new_cover' => coverUpload()], $admin);
    $first = $post->coverFiles();

    $saver->save($post, ['new_cover' => coverUpload(600, 600)], $admin);
    Storage::disk('public')->assertMissing($first);
    expect($post->cover_width)->toBe(600)->and(Storage::disk('local')->files(HomeImages::TEMP_DIRECTORY))->toBe([]);

    $second = $post->coverFiles();
    $saver->save($post, ['remove_cover' => true], $admin);
    expect($post->cover_path)->toBeNull();
    Storage::disk('public')->assertMissing($second);
});

it('turns file attachments of the editor off (BL-04)', function (): void {
    $this->actingAs(blogAdmin());

    Livewire::test(CreateBlogPost::class)->assertFormFieldExists('content', fn (RichEditor $field): bool => ! $field->hasFileAttachments()
        && ! collect($field->getToolbarButtons())->flatten()->contains('attachFiles'));
});

it('validates the slug format, uniqueness and lengths (BL-22)', function (): void {
    $this->actingAs(blogAdmin());
    article(['slug' => 'zanyat']);

    Livewire::test(CreateBlogPost::class)
        ->fillForm(['title' => str_repeat('я', 201), 'slug' => 'Плохой адрес', 'excerpt' => str_repeat('а', 301)])
        ->call('create')
        ->assertHasFormErrors(['title', 'slug', 'excerpt']);
    Livewire::test(CreateBlogPost::class)->fillForm(['title' => 'x', 'slug' => 'zanyat'])->call('create')->assertHasFormErrors(['slug']);
});

it('lets staff without blog.publish write drafts only; submitted status and date change nothing (BL-03, BL-23)', function (): void {
    $author = blogAuthor();
    $this->actingAs($author);

    Livewire::test(CreateBlogPost::class)
        ->fillForm(['title' => 'Черновик автора'])
        ->set('data.status', 'published')->set('data.published_at', '2026-01-01 10:00:00')
        ->call('create')->assertHasNoFormErrors();

    $post = BlogPost::query()->sole();
    expect($post->status)->toBe(BlogPostStatus::Draft)->and($post->published_at)->toBeNull();

    app(BlogPostSaver::class)->save($post, ['status' => 'published', 'published_at' => '2026-01-01 10:00'], $author);
    expect($post->refresh()->status)->toBe(BlogPostStatus::Draft);

    expect(fn () => app(BlogPublisher::class)->publish($post, $author))->toThrow(AuthorizationException::class);
    expect(fn () => app(BlogPublisher::class)->publishMany([$post], $author))->toThrow(AuthorizationException::class);
});

it('does not let staff without blog.publish edit, date or unpublish a published article; they read it (BL-23)', function (): void {
    $post = article(['title' => 'Опубликованная']);
    $author = blogAuthor();
    $this->actingAs($author);

    expect($author->can('update', $post))->toBeFalse()->and($author->can('view', $post))->toBeTrue();
    $this->get(BlogPostResource::getUrl('edit', ['record' => $post]))->assertForbidden();
    $this->get(BlogPostResource::getUrl('view', ['record' => $post]))->assertOk()->assertSee('Опубликованная');

    expect(fn () => app(BlogPostSaver::class)->save($post, ['title' => 'Взлом'], $author))->toThrow(AuthorizationException::class);
    expect(fn () => app(BlogPublisher::class)->unpublish($post, $author))->toThrow(AuthorizationException::class);

    Livewire::test(ListBlogPosts::class)
        ->assertTableActionHidden('publish', $post)
        ->assertTableActionHidden('unpublish', $post)
        ->assertTableBulkActionHidden('publish')
        ->assertTableBulkActionHidden('unpublish');
});

it('lets staff with blog.delete only delete a draft (BL-23)', function (): void {
    $author = blogAuthor();
    $this->actingAs($author);
    $draft = BlogPost::factory()->create();
    $others = BlogPost::factory()->count(2)->create();

    expect($author->can('delete', $draft))->toBeTrue();
    Livewire::test(ListBlogPosts::class)->callTableAction('delete', $draft);
    Livewire::test(ListBlogPosts::class)->callTableBulkAction('delete', $others);

    expect(BlogPost::query()->count())->toBe(0);
});

it('does not let them delete a published or scheduled article, alone or in bulk (BL-23)', function (): void {
    $author = blogAuthor();
    $this->actingAs($author);
    $draft = BlogPost::factory()->create();
    $published = article();
    $scheduled = article(['published_at' => now()->addDay()]);

    foreach ([$published, $scheduled] as $post) {
        expect($author->can('delete', $post))->toBeFalse();
        expect(fn () => app(BlogPostSaver::class)->delete($post, $author))->toThrow(AuthorizationException::class);
        expect(fn () => app(BlogPostSaver::class)->deleteMany([$draft, $post], $author))->toThrow(AuthorizationException::class);
        Livewire::test(ListBlogPosts::class)->assertTableActionHidden('delete', $post);
    }

    Livewire::test(ListBlogPosts::class)->callTableBulkAction('delete', [$draft, $published])->assertNotified(__('blog.errors.delete_published'));

    expect(BlogPost::query()->count())->toBe(3);
});

it('lets staff with blog.delete and blog.publish delete published and scheduled articles (BL-23)', function (): void {
    $editor = staffWith(['dashboard.view', 'blog.view', 'blog.delete', 'blog.publish']);
    $this->actingAs($editor);
    $published = article();
    $scheduled = article(['published_at' => now()->addDay()]);
    $bulk = [article(), BlogPost::factory()->create()];

    expect($editor->can('delete', $published))->toBeTrue()->and($editor->can('delete', $scheduled))->toBeTrue();
    Livewire::test(ListBlogPosts::class)->callTableAction('delete', $published);
    app(BlogPostSaver::class)->delete($scheduled, $editor);
    Livewire::test(ListBlogPosts::class)->callTableBulkAction('delete', $bulk);

    expect(BlogPost::query()->count())->toBe(0);
});

it('publishes, reschedules and unpublishes, and journals it (BL-03, BL-23)', function (): void {
    $admin = blogAdmin();
    $this->actingAs($admin);
    $post = BlogPost::factory()->create(['title' => 'Статья']);

    Livewire::test(ListBlogPosts::class)->callTableAction('publish', $post);
    expect($post->refresh()->isVisible())->toBeTrue();

    Livewire::test(EditBlogPost::class, ['record' => $post->id])
        ->fillForm(['published_at' => '2026-12-28 09:00:00'])->call('save')->assertHasNoFormErrors();
    expect($post->refresh()->isScheduled())->toBeTrue()->and($post->announced_at)->toBeNull();

    Livewire::test(ListBlogPosts::class)->callTableAction('unpublish', $post);
    expect($post->refresh()->status)->toBe(BlogPostStatus::Draft);

    expect(AdminAuditEntry::query()->orderBy('id')->pluck('action')->all())
        ->toBe([AuditAction::BlogPostPublished->value, AuditAction::BlogPostUnpublished->value])
        ->and(AdminAuditEntry::query()->value('data'))->toBe(['title' => 'Статья']);
});

it('announces a scheduled article once when its time comes (BL-03, NF-99)', function (): void {
    $post = app(BlogPostSaver::class)->save(null, ['title' => 'Утро', 'status' => 'published', 'published_at' => '2026-12-28 09:00'], blogAdmin());
    $publisher = app(BlogPublisher::class);
    expect($publisher->announceDue())->toBe([]);

    Carbon::setTestNow('2026-12-28 09:05:00');
    $updated = $post->refresh()->updated_at;

    expect(array_column($publisher->announceDue(), 'id'))->toBe([$post->id])
        ->and($post->refresh()->announced_at)->not->toBeNull()
        ->and($post->updated_at->equalTo($updated))->toBeTrue()
        ->and($publisher->announceDue())->toBe([]);
});

it('makes a draft copy with its own files (BL-22)', function (): void {
    $admin = blogAdmin();
    $this->actingAs($admin);
    Storage::disk('public')->put('home/one-1600.webp', 'l');
    Storage::disk('public')->put('home/one-800.webp', 's');
    $post = app(BlogPostSaver::class)->save(null, ['title' => 'Оригинал', 'status' => 'published', 'new_cover' => coverUpload()], $admin);
    $post->update(['blocks' => [homeBlock('image', ['image' => ['large' => 'home/one-1600.webp', 'small' => 'home/one-800.webp', 'width' => 1600, 'height' => 800]])]]);

    Livewire::test(ListBlogPosts::class)->callTableAction('copy', $post);
    $copy = BlogPost::query()->whereKeyNot($post->id)->sole();

    expect($copy->status)->toBe(BlogPostStatus::Draft)->and($copy->published_at)->toBeNull()->and($copy->slug)->not->toBe($post->slug)
        ->and($copy->title)->toBe('Оригинал (копия)')
        ->and($copy->cover_path)->not->toBe($post->cover_path)
        ->and($copy->blocks[0]['data']['image']['large'])->not->toBe('home/one-1600.webp');

    foreach ([...$copy->coverFiles(), $copy->blocks[0]['data']['image']['large'], $copy->blocks[0]['data']['image']['small']] as $file) {
        Storage::disk('public')->assertExists($file);
    }

    app(BlogPostSaver::class)->delete($post->fresh(), $admin);
    Storage::disk('public')->assertExists($copy->coverFiles());
    Storage::disk('public')->assertExists($copy->blocks[0]['data']['image']['large']);
});

it('deletes the files of the cover and blocks with the article and journals it (BL-04, BL-25)', function (): void {
    $admin = blogAdmin();
    $this->actingAs($admin);
    Storage::disk('public')->put('home/one-1600.webp', 'l');
    Storage::disk('public')->put('home/one-800.webp', 's');
    $post = app(BlogPostSaver::class)->save(null, ['title' => 'A', 'new_cover' => coverUpload()], $admin);
    $post->update(['blocks' => [homeBlock('image', ['image' => ['large' => 'home/one-1600.webp', 'small' => 'home/one-800.webp', 'width' => 1600, 'height' => 800]])]]);
    $files = [...$post->coverFiles(), 'home/one-1600.webp', 'home/one-800.webp'];

    Livewire::test(ListBlogPosts::class)->callTableAction('delete', $post);

    expect(BlogPost::query()->count())->toBe(0)
        ->and(AdminAuditEntry::query()->latest('id')->value('action'))->toBe(AuditAction::BlogPostDeleted->value);
    Storage::disk('public')->assertMissing($files);
});

it('runs bulk actions and shows the state tabs within 12 queries (BL-22)', function (): void {
    $this->actingAs(blogAdmin());
    $rubric = BlogRubric::factory()->create();
    $drafts = BlogPost::factory()->count(3)->create(['rubric_id' => $rubric->id]);
    $scheduled = BlogPost::factory()->published(now()->addDay())->create(['title' => 'Позже']);

    Livewire::test(ListBlogPosts::class)->set('activeTab', 'scheduled')->assertCanSeeTableRecords([$scheduled])->assertCanNotSeeTableRecords($drafts)->assertSee('Запланирована');
    Livewire::test(ListBlogPosts::class)->filterTable('rubric_id', $rubric->id)->assertCanSeeTableRecords($drafts)->assertCanNotSeeTableRecords([$scheduled]);
    Livewire::test(ListBlogPosts::class)->callTableBulkAction('publish', $drafts);
    expect(BlogPost::query()->visible()->count())->toBe(3);

    Livewire::test(ListBlogPosts::class);
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListBlogPosts::class)->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBeLessThanOrEqual(12);

    Livewire::test(ListBlogPosts::class)->callTableBulkAction('delete', $drafts);
    expect(BlogPost::query()->count())->toBe(1);
});

it('manages rubrics: creation, posts count, deletion clears the rubric of articles (BL-05, BL-23)', function (): void {
    $this->actingAs(blogAdmin());

    Livewire::test(CreateBlogRubric::class)->fillForm(['name' => 'Обзоры товаров'])->call('create')->assertHasNoFormErrors();
    $rubric = BlogRubric::query()->sole();
    expect($rubric->slug)->toBe('obzory-tovarov');
    $post = article(['rubric_id' => $rubric->id]);

    Livewire::test(ListBlogRubrics::class)->assertSee('Обзоры товаров')->callTableAction('delete', $rubric);
    expect($post->refresh()->rubric_id)->toBeNull()
        ->and(AdminAuditEntry::query()->latest('id')->value('action'))->toBe(AuditAction::BlogRubricDeleted->value);
});

it('refuses the admin pages without blog.view (BL-23)', function (): void {
    $this->actingAs(staffWith(['dashboard.view']))->get(BlogPostResource::getUrl())->assertForbidden();
    $this->actingAs(staffWith(['dashboard.view', 'blog.view']))->get(BlogPostResource::getUrl())->assertOk();
});

it('accepts only the date format of the picker (BL-22)', function (): void {
    $admin = blogAdmin();
    $saver = app(BlogPostSaver::class);

    foreach (['garbage-date', 'tomorrow', '+1 day', '2026-13-40 10:00', ['x']] as $value) {
        expect(fn () => $saver->save(null, ['title' => 'A', 'status' => 'published', 'published_at' => $value], $admin))
            ->toThrow(ValidationException::class);
    }

    expect(BlogPost::query()->count())->toBe(0);
    expect($saver->save(null, ['title' => 'A', 'status' => 'published', 'published_at' => '2026-12-28 09:00:00'], $admin)->published_at->format('Y-m-d H:i'))->toBe('2026-12-28 09:00');
});

it('copies an article without a cover when a variant of its file is missing (BL-22)', function (): void {
    $admin = blogAdmin();
    $saver = app(BlogPostSaver::class);
    $post = $saver->save(null, ['title' => 'A', 'cover_alt' => 'alt', 'new_cover' => coverUpload()], $admin);
    Storage::disk('public')->delete($post->coverFile(480));

    $copy = $saver->duplicate($post, $admin);

    expect($copy->only(['cover_path', 'cover_width', 'cover_height', 'cover_alt']))
        ->toBe(['cover_path' => null, 'cover_width' => null, 'cover_height' => null, 'cover_alt' => null])
        ->and(Storage::disk('public')->files('blog'))->toHaveCount(2);
});

it('refuses a copy without blog.create (BL-23)', function (): void {
    $post = BlogPost::factory()->create();
    $editor = staffWith(['dashboard.view', 'blog.view', 'blog.update']);
    $this->actingAs($editor);

    expect(fn () => app(BlogPostSaver::class)->duplicate($post, $editor))->toThrow(AuthorizationException::class);
    Livewire::test(ListBlogPosts::class)->assertTableActionHidden('copy', $post);
    expect(BlogPost::query()->count())->toBe(1);
});

it('gives the «Менеджер» role every blog right by default (BL-23, NF-98)', function (): void {
    $manager = User::factory()->create(['role_id' => roleId(SystemRole::Manager)]);

    foreach (['view', 'create', 'update', 'delete', 'publish'] as $action) {
        expect(PermissionRegistry::managerDefaults())->toContain('blog.'.$action)
            ->and(app(PermissionService::class)->allows($manager, 'blog.'.$action))->toBeTrue();
    }
});

it('drops an article from the list, RSS, «Читайте также» and the home block at once (BL-12)', function (string $operation): void {
    $admin = blogAdmin();
    article(['slug' => 'ostaetsya', 'title' => 'Остаётся на месте', 'published_at' => now()->subWeek()]);
    $post = article(['title' => 'Исчезающая статья']);
    storeHomeBlocks([homeBlock('posts', ['title' => 'Из блога', 'count' => 3])]);
    $urls = ['/blog', '/blog/rss.xml', '/blog/ostaetsya', '/'];

    foreach ($urls as $url) {
        $this->get($url)->assertOk()->assertSee('Исчезающая статья');
    }

    match ($operation) {
        'unpublish' => app(BlogPublisher::class)->unpublish($post, $admin),
        'delete' => app(BlogPostSaver::class)->delete($post, $admin),
        'reschedule' => app(BlogPublisher::class)->publish($post, $admin, now()->addWeek()),
    };

    foreach ($urls as $url) {
        expect(str_contains((string) $this->get($url)->assertOk()->getContent(), 'Исчезающая статья'))->toBeFalse($url);
    }
})->with(['unpublish', 'delete', 'reschedule']);

it('escapes the rubric name, the cover alt and the meta fields and cleans content:encoded (NF-101)', function (): void {
    enableBlog(['blog_rss_full_text' => true]);
    $payload = '"><script>alert(1)</script>';
    $rubric = BlogRubric::factory()->create(['name' => $payload, 'slug' => 'r', 'description' => $payload, 'meta_title' => $payload, 'meta_description' => $payload]);
    $post = article(['slug' => 'x', 'rubric_id' => $rubric->id, 'cover_alt' => $payload, 'meta_title' => $payload, 'meta_description' => $payload,
        'content' => '<p onclick="alert(2)">ok<img src="/a.png" onerror="alert(3)"></p><script>alert(4)</script><a href="javascript:alert(5)">l</a>']);
    $post->forceFill(['cover_path' => 'blog/abc.webp', 'cover_width' => 1600, 'cover_height' => 800])->save();

    foreach (['/blog', '/blog/rubric/r', '/blog/x', '/blog/rss.xml'] as $url) {
        expect($this->get($url)->assertOk()->getContent())->not->toContain('<script>alert')->not->toContain('onerror')->not->toContain('javascript:alert');
    }

    $xml = simplexml_load_string($this->get('/blog/rss.xml')->getContent());
    $encoded = (string) $xml->channel->item[0]->children('content', true)->encoded;

    expect($encoded)->toContain('ok')->not->toContain('<script')->not->toContain('onclick')->not->toContain('onerror')->not->toContain('javascript:');
});
