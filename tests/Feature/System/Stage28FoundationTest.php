<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\BlogPostStatus;
use App\Enums\CollectionMode;
use App\Filament\Pages\Settings\ManageContentSettings;
use App\Filament\Pages\Settings\Sections\Content\BlocksTab;
use App\Filament\Pages\Settings\Sections\Content\BlogTab;
use App\Filament\Pages\Settings\Sections\Content\CollectionsTab;
use App\Models\AdminAuditEntry;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Product;
use App\Models\User;
use App\Services\Users\PermissionRegistry;
use App\Settings\ContentSettings;
use App\Settings\LoyaltySettings;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/home.php';

/**
 * Stage 28 «Блог и подборки» foundation (TZ section 39): settings, rights, tables, models and the «nothing changed
 * after migrate» baseline. The fixtures in tests/Fixtures/stage28-baseline were recorded against the code of stage 27;
 * run with UPDATE_SNAPSHOTS=1 only when a change of that markup is intended.
 */
beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-12-24 12:00:00');
});

function baselineCatalog(): void
{
    $category = Category::factory()->create(['id' => 911, 'name' => 'Обувь', 'slug' => 'obuv', 'description' => '<p>Описание категории</p>']);
    Category::factory()->childOf($category)->create(['id' => 912, 'name' => 'Кроссовки', 'slug' => 'krossovki']);
    Product::factory()->inCategory($category)->create([
        'id' => 9101, 'name' => 'Ботинки', 'sku' => 'BASE-1', 'brand' => 'Марка', 'short_description' => 'Описание',
        'description' => '<p>Текст</p>', 'base_price' => '500.00', 'stock_qty' => 5, 'created_at' => Carbon::parse('2026-01-01'),
    ]);
    Page::factory()->create(['id' => 921, 'title' => 'О компании', 'slug' => 'snimok-stranicy', 'content' => '<p>Мы здесь</p>', 'updated_at' => Carbon::parse('2026-01-01')]);
}

/** The whole response of a storefront address with random parts removed, and its cold-cache query count. */
function baselineDocument(string $url): string
{
    Cache::flush();
    // LP-29: the product card reads the loyalty settings group; in production it comes from the settings cache.
    app(LoyaltySettings::class)->points_enabled;
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = test()->get($url)->assertOk();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    $body = (string) $response->getContent();
    // Random per request, or dependent on the checkout path (Livewire keys hash the view path) and the Livewire build.
    $body = preg_replace([
        '~name="_token" value="[^"]*"~', '~name="csrf-token" content="[^"]*"~', '~home-(cat|bento)-[A-Za-z0-9]{6}~',
        '~data-csrf="[^"]*"~', '~wire:snapshot="[^"]*"~', '~wire:id="[^"]*"~',
        '~wire:key="lw-[^"]*"~', '~livewire-[0-9a-f]{8}(?![0-9a-f])~', '~(livewire(?:\.min)?\.js\?id=)[0-9a-f]+~',
    ], [
        'name="_token" value="CSRF"', 'name="csrf-token" content="CSRF"', 'home-$1-ID',
        'data-csrf="CSRF"', 'wire:snapshot="X"', 'wire:id="X"',
        'wire:key="lw-X"', 'livewire-X', '$1X',
    ], $body);

    return $body."\nqueries: ".$queries."\n";
}

it('serves pages, categories, products and the home page as before stage 28 while nothing is configured (NF-97)', function (string $name, string $url): void {
    baselineCatalog();

    $body = baselineDocument($url);
    $file = __DIR__.'/../../Fixtures/stage28-baseline/'.$name.'.txt';

    if (getenv('UPDATE_SNAPSHOTS') === '1') {
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, $body);
    }

    expect($body)->toBe(file_get_contents($file));
})->with([
    ['home', '/'],
    ['category', '/catalog/obuv'],
    ['page', '/page/snimok-stranicy'],
    ['product', '/product/botinki'],
    ['robots', '/robots.txt'],
    ['llms', '/llms.txt'],
]);

// ------------------------------------------------------------------ settings (NF-97)

it('opens the settings page with the live tabs, saves it without touching hidden tabs and journals it (NF-97)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    expect(ManageContentSettings::canAccess())->toBeTrue()
        ->and([BlogTab::isLive(), CollectionsTab::isLive(), BlocksTab::isLive()])->toBe([true, true, true]);
    $this->get(ManageContentSettings::getUrl())->assertOk()->assertSee('Блог и подборки');

    $settings = app(ContentSettings::class);
    $settings->blog_title = 'Журнал';
    $settings->save();

    Livewire::test(ManageContentSettings::class)->fillForm(['faq_json_ld' => false])->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(ContentSettings::class);

    expect(app(ContentSettings::class)->faq_json_ld)->toBeFalse()
        ->and(app(ContentSettings::class)->blog_title)->toBe('Журнал')
        ->and(AdminAuditEntry::query()->latest('id')->value('action'))->toBe(AuditAction::ContentSettingsChanged->value);
});

it('opens the settings page only with its rights (NF-98)', function (): void {
    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.update']));
    expect(ManageContentSettings::canAccess())->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'settings.content.view']));
    expect(ManageContentSettings::canAccess())->toBeTrue()
        ->and(Livewire::test(ManageContentSettings::class)->instance()->canEdit())->toBeFalse();
});

it('names every new permission and journal action in Russian (NF-98)', function (): void {
    foreach ([...PermissionRegistry::forSection('blog'), ...PermissionRegistry::forSection('collections'), ...PermissionRegistry::forSection('settings.content')] as $permission) {
        expect(PermissionRegistry::label($permission))->not->toContain('roles.');
    }

    foreach (AuditAction::cases() as $action) {
        expect($action->label())->not->toBe($action->value);
    }
});

// ------------------------------------------------------------------ tables and models (BL-24, CL-27, NF-103)

it('stores articles, rubrics and collections with their factories', function (): void {
    $rubric = BlogRubric::factory()->create();
    $post = BlogPost::factory()->published()->create(['rubric_id' => $rubric->id, 'related_ids' => [1, 2]]);
    $collection = Collection::factory()->rules(['brands' => ['Марка']])->create(['filter_category_id' => Category::factory()->create()->id]);
    $collection->products()->attach(Product::factory()->create()->id, ['sort_order' => 1]);

    expect($post->refresh()->status)->toBe(BlogPostStatus::Published)
        ->and($post->rubric?->is($rubric))->toBeTrue()
        ->and($post->related_ids)->toBe([1, 2])
        ->and($collection->refresh()->mode)->toBe(CollectionMode::Rules)
        ->and($collection->rules)->toBe(['brands' => ['Марка']])
        ->and($collection->is_active)->toBeFalse()
        ->and($collection->products)->toHaveCount(1)
        ->and(fn () => new BlogPost(['status' => 'published']))->toThrow(MassAssignmentException::class)
        ->and(fn () => new BlogPost(['published_at' => now()]))->toThrow(MassAssignmentException::class)
        ->and((new BlogPost)->status)->toBe(BlogPostStatus::Draft);

    $rubric->delete();
    expect($post->refresh()->rubric_id)->toBeNull();
    $collection->delete();
    expect(DB::table('collection_products')->count())->toBe(0);
});

it('adds the columns of pages, categories and menu items as null (PB-02, NF-103)', function (): void {
    expect(Page::factory()->create()->refresh()->blocks)->toBeNull()
        ->and(Category::factory()->create()->refresh()->blocks_top)->toBeNull()
        ->and(Schema::hasColumns('menu_items', ['blog_rubric_id', 'collection_id']))->toBeTrue();
});
