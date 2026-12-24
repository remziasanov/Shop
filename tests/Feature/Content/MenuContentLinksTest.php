<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/blog.php';

use App\Enums\MenuLinkType;
use App\Filament\Resources\MenuItems\Pages\CreateMenuItem;
use App\Models\BlogRubric;
use App\Models\CustomerGroup;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Content\MenuService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(fn () => Cache::flush());

/** @return array<string, string> label => URL of the header */
function headerLinks(): array
{
    CatalogVersion::bump();

    return array_column(app(MenuService::class)->all()['header'], 'url', 'label');
}

function contentItem(MenuLinkType $type, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['link_type' => $type, 'label' => $type->value, 'url' => null] + $attributes);
}

it('shows blog items only while the blog is on and has something to read (BL-13)', function (): void {
    $rubric = BlogRubric::factory()->create(['slug' => 'sovety']);
    contentItem(MenuLinkType::Blog);
    contentItem(MenuLinkType::BlogRubric, ['blog_rubric_id' => $rubric->id]);

    expect(headerLinks())->toBe([]);

    enableBlog();
    expect(headerLinks())->toBe([]);

    $post = article(['rubric_id' => null]);
    expect(headerLinks())->toBe(['blog' => '/blog']);

    $post->update(['rubric_id' => $rubric->id]);
    expect(headerLinks())->toBe(['blog' => '/blog', 'blog_rubric' => '/blog/rubric/sovety']);

    $rubric->update(['is_active' => false]);
    expect(headerLinks())->toBe(['blog' => '/blog']);

    enableBlog(['blog_enabled' => false]);
    expect(headerLinks())->toBe([]);
});

it('hides a collection item while it is off, outside its period or closed to the group (CL-23)', function (): void {
    $collection = colRules(['new_days' => 30], ['slug' => 'leto']);
    contentItem(MenuLinkType::Collection, ['collection_id' => $collection->id]);
    contentItem(MenuLinkType::Collections);
    sellable();

    expect(headerLinks())->toBe([]);

    colEnable();
    expect(headerLinks())->toBe(['collection' => '/collections/leto', 'collections' => '/collections']);

    $collection->update(['ends_at' => now()->subMinute()]);
    expect(headerLinks())->toBe([]);

    $collection->update(['ends_at' => null, 'visible_group_ids' => [CustomerGroup::retail()->id]]);
    expect(headerLinks())->toBe([]);

    $collection->update(['visible_group_ids' => null, 'is_active' => false]);
    expect(headerLinks())->toBe([]);

    $collection->update(['is_active' => true]);
    colEnable(['collections_index_enabled' => false]);
    expect(headerLinks())->toBe(['collection' => '/collections/leto']);
});

it('adds at most two queries for items of the new types on a cold menu (NF-100)', function (): void {
    enableBlog();
    colEnable();
    $rubric = BlogRubric::factory()->create();
    article(['rubric_id' => $rubric->id]);
    $collection = colRules(['new_days' => 30]);

    $count = function (): int {
        CatalogVersion::bump();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MenuService::class)->all();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count();
    $plain = $count();

    contentItem(MenuLinkType::Blog);
    contentItem(MenuLinkType::BlogRubric, ['blog_rubric_id' => $rubric->id]);
    contentItem(MenuLinkType::Collection, ['collection_id' => $collection->id]);

    expect($count())->toBeLessThanOrEqual($plain + 2)->and(headerLinks())->toHaveCount(3);
});

it('offers the new types in the form only while their feature is on and keeps one target (BL-13, CL-23)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    expect(array_keys(MenuLinkType::options()))->toBe(['category', 'page', 'url']);

    enableBlog();
    colEnable();
    expect(array_keys(MenuLinkType::options()))->toBe(['category', 'page', 'url', 'blog', 'blog_rubric', 'collection', 'collections']);

    $rubric = BlogRubric::factory()->create();

    Livewire::test(CreateMenuItem::class)
        ->fillForm(['label' => 'Советы', 'link_type' => 'blog_rubric', 'blog_rubric_id' => $rubric->id])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateMenuItem::class)
        ->fillForm(['label' => 'Подборка', 'link_type' => 'collection'])
        ->call('create')
        ->assertHasFormErrors(['collection_id']);

    $item = MenuItem::query()->where('label', 'Советы')->firstOrFail();
    expect($item->blog_rubric_id)->toBe($rubric->id);
    $item->update(['link_type' => MenuLinkType::Blog]);
    expect($item->refresh()->blog_rubric_id)->toBeNull();
});
