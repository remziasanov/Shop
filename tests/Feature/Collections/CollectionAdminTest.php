<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\CollectionMode;
use App\Enums\PromoLinkTargetType;
use App\Enums\StorefrontSection;
use App\Filament\Pages\Settings\ManageContentSettings;
use App\Filament\Resources\Collections\CollectionResource;
use App\Filament\Resources\Collections\Pages\CreateCollection;
use App\Filament\Resources\Collections\Pages\EditCollection;
use App\Filament\Resources\Collections\Pages\ListCollections;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\PromoLinks\Pages\CreatePromoLink;
use App\Models\AdminAuditEntry;
use App\Models\Category;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\PromoLink;
use App\Models\User;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\SlugService;
use App\Services\Collections\CollectionRules;
use App\Services\Collections\Collections;
use App\Services\Collections\CollectionSaver;
use App\Services\Collections\Contracts\CollectionScope;
use App\Services\Promo\PromoLinkResolver;
use App\Services\Promo\PromoLinkSaver;
use App\Settings\ContentSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/home.php';

beforeEach(function (): void {
    Cache::flush();
    Storage::fake('public');
    Storage::fake('local');
    colEnable();
    $this->actingAs(User::factory()->admin()->create());
    $this->category = Category::factory()->create(['name' => 'Обувь', 'slug' => 'obuv']);
});

function colAudit(): array
{
    return AdminAuditEntry::query()->where('subject_type', 'collections')->orderBy('id')->pluck('action')->map(fn ($a) => $a instanceof AuditAction ? $a->value : $a)->all();
}

it('has nothing in the admin while collections are off (CL-01)', function (): void {
    colEnable(['collections_enabled' => false]);

    expect(CollectionResource::canAccess())->toBeFalse();
    $this->get('/admin/collections')->assertForbidden();
});

it('creates a manual collection with the order of the form and «Порядок подборки» (CL-03, CL-11, CL-24)', function (): void {
    [$a, $b] = [groupProduct($this->category, 'Альфа'), groupProduct($this->category, 'Бета')];

    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Выбор редакции', 'mode' => 'manual', 'product_ids' => [$b->id, $a->id], 'is_active' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $collection = Collection::query()->firstOrFail();
    expect($collection->slug)->toBe(app(SlugService::class)->normalize('Выбор редакции'))
        ->and($collection->default_sort)->toBe('manual')
        ->and($collection->products()->pluck('products.id')->all())->toBe([$b->id, $a->id])
        ->and($collection->rules)->toBeNull()
        ->and(colAudit())->toBe([AuditAction::CollectionCreated->value]);
});

it('creates a rule collection from the form, checked against the catalog and never «all products» (CL-04)', function (): void {
    groupProduct($this->category, 'Товар', ['brand' => 'A']);

    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Пустая', 'mode' => 'rules', 'rule_in_stock' => true])
        ->call('create')
        ->assertHasFormErrors(['rule_categories']);

    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Бренд', 'mode' => 'rules', 'rule_brands' => ['A'], 'rule_price_to' => '3000', 'rule_in_stock' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $collection = Collection::query()->where('name', 'Бренд')->firstOrFail();
    expect($collection->rules)->toEqual(['brands' => ['A'], 'price_to' => 300000, 'in_stock' => true])
        ->and($collection->default_sort)->toBe('default');
});

it('drops unknown values from the rules but keeps the emptied condition (CL-04)', function (): void {
    groupProduct($this->category, 'Товар', ['brand' => 'A']);

    $collection = app(CollectionSaver::class)->save(null, ['name' => 'X', 'mode' => 'rules', 'rule_brands' => ['Нет'], 'rule_categories' => [9999]]);

    expect($collection->rules)->toBe(['categories' => [], 'brands' => []])
        ->and(app(CollectionScope::class)->apply(Product::query(), $collection->id))->toBeFalse();
});

it('never takes the stored JSON or a file path from the request (NF-101)', function (): void {
    $collection = app(CollectionSaver::class)->save(null, [
        'name' => 'X', 'mode' => 'manual', 'rules' => ['brands' => ['evil']], 'image_path' => 'products/1/a.webp', 'period_announced' => 'x',
    ]);

    expect($collection->rules)->toBeNull()->and($collection->image_path)->toBeNull();
});

it('writes a slug change as a 301 and journals rule changes and switching (CL-02, CL-26)', function (): void {
    groupProduct($this->category, 'Товар', ['brand' => 'A']);
    $saver = app(CollectionSaver::class);
    $collection = $saver->save(null, ['name' => 'Старое', 'mode' => 'rules', 'rule_brands' => ['A'], 'rule_categories' => [], 'is_active' => true]);

    $saver->save($collection, ['slug' => 'novoe', 'rule_brands' => ['A'], 'rule_categories' => [$this->category->id], 'is_active' => false]);

    expect(colAudit())->toBe([AuditAction::CollectionCreated->value, AuditAction::CollectionUpdated->value, AuditAction::CollectionDisabled->value]);
    $saver->save($collection, ['is_active' => true]);
    $this->get('/collections/staroe')->assertRedirect('/collections/novoe');
});

it('changes the catalog version once per save, after commit (CL-08)', function (): void {
    $collection = colManual([]);
    $before = CatalogVersion::current();

    DB::transaction(function () use ($collection): void {
        app(CollectionSaver::class)->save($collection, ['name' => 'Новое', 'product_ids' => [groupProduct($this->category, 'Товар')->id]]);
    });

    expect(CatalogVersion::current())->not->toBe($before);
});

it('saves the cover in two sizes, replaces it and deletes it with the collection (CL-02)', function (): void {
    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'С картинкой', 'mode' => 'manual', 'new_image' => [UploadedFile::fake()->image('a.jpg', 1800, 1200)]])
        ->call('create')
        ->assertHasNoFormErrors();

    $collection = Collection::query()->firstOrFail();
    $path = $collection->image_path;
    $large = str_replace('-800.', '-1600.', $path);
    expect($path)->toStartWith('collections/')->and(Storage::disk('public')->exists($path))->toBeTrue()->and(Storage::disk('public')->exists($large))->toBeTrue();

    Livewire::test(EditCollection::class, ['record' => $collection->getRouteKey()])->fillForm(['remove_image' => true])->call('save')->assertHasNoFormErrors();
    expect($collection->refresh()->image_path)->toBeNull()->and(Storage::disk('public')->exists($path))->toBeFalse()->and(Storage::disk('public')->exists($large))->toBeFalse();
});

it('copies the files with «Создать копию», switched off with a new slug (CL-24)', function (): void {
    Storage::disk('public')->put('collections/a-800.webp', 'x');
    Storage::disk('public')->put('collections/a-1600.webp', 'x');
    Storage::disk('public')->put('home/b-large.webp', 'x');
    Storage::disk('public')->put('home/b-small.webp', 'x');
    $source = Collection::factory()->active()->create([
        'name' => 'Оригинал', 'image_path' => 'collections/a-800.webp',
        'blocks_top' => [homeBlock('image', ['image' => ['large' => 'home/b-large.webp', 'small' => 'home/b-small.webp', 'width' => 10, 'height' => 10], 'image_alt' => 'alt'])],
    ]);
    $source->products()->attach(groupProduct($this->category, 'Товар')->id, ['sort_order' => 1]);

    Livewire::test(ListCollections::class)->callTableAction('duplicate', $source);

    $copy = Collection::query()->whereKeyNot($source->id)->firstOrFail();
    $image = $copy->blocks_top[0]['data']['image'];
    expect($copy->is_active)->toBeFalse()
        ->and($copy->slug)->not->toBe($source->slug)
        ->and($copy->products)->toHaveCount(1)
        ->and($copy->image_path)->not->toBe($source->image_path)
        ->and($image['large'])->not->toBe('home/b-large.webp')
        ->and(Storage::disk('public')->exists($copy->image_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($image['small']))->toBeTrue();

    // Deleting the copy leaves the files of the original.
    Livewire::test(ListCollections::class)->callTableAction('delete', $copy);
    expect(Storage::disk('public')->exists($copy->image_path))->toBeFalse()
        ->and(Storage::disk('public')->exists($image['large']))->toBeFalse()
        ->and(Storage::disk('public')->exists('collections/a-800.webp'))->toBeTrue()
        ->and(Storage::disk('public')->exists('home/b-large.webp'))->toBeTrue()
        ->and(colAudit())->toContain(AuditAction::CollectionDeleted->value);
});

it('saves blocks of a collection and shows them on the first page only (PB-02, PB-04)', function (): void {
    groupProduct($this->category, 'Товар', ['brand' => 'A']);
    $collection = colRules(['brands' => ['A']]);

    Livewire::test(EditCollection::class, ['record' => $collection->getRouteKey()])
        ->fillForm(['blocks_top' => [homeBlock('text', ['content' => '<p>Над товарами</p>'])]])
        ->call('save')
        ->assertHasNoFormErrors();

    CatalogVersion::bump();
    expect((string) colPage($collection)->getContent())->toContain('Над товарами')
        ->and((string) colPage($collection, '?price_to=100000')->getContent())->not->toContain('Над товарами');
});

it('adds products in bulk to a manual collection, skipping duplicates and keeping the limit (CL-03, CL-26)', function (): void {
    $products = Product::factory()->count(3)->inCategory($this->category)->create();
    $collection = colManual([$products[0]->id]);
    $rules = colRules(['brands' => ['A']]);

    Livewire::test(ListProducts::class)
        ->callTableBulkAction('add_to_collection', $products, ['collection_id' => $collection->id])
        ->assertNotified();

    expect($collection->products()->count())->toBe(3)
        ->and(app(CollectionSaver::class)->addProducts($collection, $products->pluck('id')->all()))->toBe(['added' => 0, 'skipped' => 3, 'over_limit' => 0]);

    expect(fn () => app(CollectionSaver::class)->addProducts($rules, [$products[0]->id]))->toThrow(ValidationException::class);

    DB::table('collection_products')->where('collection_id', $collection->id)->delete();
    $many = Product::factory()->count(5)->inCategory($this->category)->create();
    foreach (range(1, 498) as $i) {
        DB::table('collection_products')->insert(['collection_id' => $collection->id, 'product_id' => Product::factory()->inCategory($this->category)->create()->id, 'sort_order' => $i]);
    }

    expect(app(CollectionSaver::class)->addProducts($collection, $many->pluck('id')->all()))->toBe(['added' => 2, 'skipped' => 0, 'over_limit' => 3]);
});

it('offers the bulk action and the resource only with the rights (CL-26, NF-98)', function (): void {
    $product = groupProduct($this->category, 'Товар');
    $collection = colManual([]);

    $this->actingAs(staffWith(['dashboard.view', 'products.view', 'products.bulk']));
    Livewire::test(ListProducts::class)->assertTableBulkActionHidden('add_to_collection');
    expect(CollectionResource::canAccess())->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'collections.view']));
    expect(CollectionResource::canAccess())->toBeTrue()
        ->and(Gate::allows('update', $collection))->toBeFalse()
        ->and(Gate::allows('create', Collection::class))->toBeFalse();
    Livewire::test(ListCollections::class)->assertTableActionHidden('duplicate', $collection)->assertTableActionHidden('delete', $collection);
});

it('checks unsaved rules for a group without saving (CL-25)', function (): void {
    groupProduct($this->category, 'Первый', ['brand' => 'A']);
    groupProduct($this->category, 'Второй', ['brand' => 'B']);

    $page = Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Проба', 'mode' => 'rules', 'rule_brands' => ['A']])
        ->call('checkRules');

    expect($page->get('rulesPreview'))->toBe(['Товаров по правилам: 1', 'Первый'])
        ->and(Collection::query()->count())->toBe(0);
});

it('lists the collections with the guest numbers in at most 12 queries on a cold cache (CL-08, CL-24)', function (): void {
    groupProduct($this->category, 'Товар', ['brand' => 'A']);
    foreach (range(1, 15) as $i) {
        colRules(['brands' => ['A']], ['name' => 'П'.$i, 'slug' => 'p'.$i]);
    }

    Livewire::test(ListCollections::class);
    CatalogVersion::bump();
    $unions = 0;
    $queries = 0;
    DB::listen(function ($query) use (&$queries, &$unions): void {
        $queries++;
        $unions += str_contains($query->sql, 'as collection_id') ? 1 : 0;
    });
    $component = Livewire::test(ListCollections::class);

    expect($unions)->toBe(1)->and($queries)->toBeLessThanOrEqual(12);
    $component->assertTableColumnStateSet('products_count', 1, Collection::query()->first());
});

it('warns about duplicates, missing values and empty results without blocking the save (CL-20, CL-24)', function (): void {
    groupProduct($this->category, 'Товар');
    $collection = colRules(['categories' => [$this->category->id]]);
    $twin = colRules(['categories' => [$this->category->id]], ['name' => 'Близнец']);

    $page = Livewire::test(EditCollection::class, ['record' => $collection->getRouteKey()]);

    expect($page->get('warnings'))->toContain('Подборка повторяет категорию «Обувь»: поисковики получат адрес категории.')
        ->and(implode(' ', $page->get('warnings')))->toContain('Близнец');
    $page->call('save')->assertHasNoFormErrors();

    $empty = colRules(['brands' => ['Нет']]);
    expect(Livewire::test(EditCollection::class, ['record' => $empty->getRouteKey()])->get('warnings'))
        ->toContain(__('collections.warnings.missing'))
        ->toContain('Сейчас для гостя в подборке нет товаров.');
});

it('leads a promo link to a collection by its id, «Ссылка устарела» when it is unavailable (CL-23)', function (): void {
    groupProduct($this->category, 'Товар', ['brand' => 'A']);
    $collection = colRules(['brands' => ['A']], ['slug' => 'podarki']);

    Livewire::test(CreatePromoLink::class)
        ->fillForm(['name' => 'Акция', 'slug' => 'akciya', 'target_type' => PromoLinkTargetType::Collection->value, 'collection_id' => $collection->id])
        ->call('create')
        ->assertHasNoFormErrors();

    $link = PromoLink::query()->firstOrFail();
    expect($link->target_id)->toBe($collection->id)
        ->and($link->target_url)->toBeNull()
        ->and(app(PromoLinkResolver::class)->resolve($link)->url)->toBe('/collections/podarki')
        ->and(app(PromoLinkSaver::class)->formState($link)['collection_id'])->toBe($collection->id);
    $this->get('/go/akciya')->assertRedirect('/collections/podarki');

    $collection->update(['is_active' => false]);
    expect(app(PromoLinkResolver::class)->resolve($link)->url)->toBeNull();
});

it('gives the «Подборки» block and the products source of page blocks their data (CL-23, PB-03)', function (): void {
    groupProduct($this->category, 'Товар А', ['brand' => 'A']);
    groupProduct($this->category, 'Товар Б', ['brand' => 'B']);
    $collection = colRules(['brands' => ['A']], ['name' => 'Подарки', 'slug' => 'podarki']);
    colRules(['brands' => ['Нет']], ['name' => 'Пустая']);
    $scope = app(CollectionScope::class);

    expect(array_map(fn ($tile) => [$tile->name, $tile->url, $tile->count], $scope->tiles(null, 12)))->toBe([['Подарки', '/collections/podarki', 1]])
        ->and($scope->url($collection->id))->toBe('/collections/podarki')
        ->and($scope->indexUrl())->toBe('/collections')
        ->and($scope->options())->toHaveCount(2);

    $query = Product::query()->storefront();
    expect($scope->apply($query, $collection->id))->toBeTrue()->and($query->pluck('name')->all())->toBe(['Товар А']);

    colEnable(['collections_enabled' => false]);
    expect($scope->tiles(null, 12))->toBe([])->and($scope->url($collection->id))->toBeNull();
});

it('opens the «Подборки» settings tab and changes the catalog version on save (NF-97)', function (): void {
    $before = CatalogVersion::current();

    Livewire::test(ManageContentSettings::class)->fillForm(['collections_title' => 'Наборы', 'collections_enabled' => false])->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(ContentSettings::class);

    expect(app(ContentSettings::class)->collections_title)->toBe('Наборы')
        ->and(CatalogVersion::current())->not->toBe($before);
});

it('keeps the settings of the collection form in «Основное» and «Правила» tabs by mode (CL-24)', function (): void {
    Livewire::test(CreateCollection::class)
        ->assertFormFieldIsVisible('product_ids')
        ->fillForm(['mode' => CollectionMode::Rules->value])
        ->assertFormFieldIsHidden('product_ids')
        ->assertFormFieldIsVisible('rule_brands');
});

it('previews rules in at most four queries (CL-25)', function (): void {
    groupProduct($this->category, 'Товар', ['brand' => 'A']);
    $access = app(CatalogAccess::class)->guest();
    $rules = CollectionRules::fromArray(['brands' => ['A'], 'categories' => [$this->category->id]]);
    app(CategoryTree::class)->descendantIds($this->category->id);
    DB::flushQueryLog();
    DB::enableQueryLog();

    $result = app(Collections::class)->preview($rules, $access);

    expect($result)->toBe(['count' => 1, 'names' => ['Товар']])->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(4);
});

it('does not widen a collection when the form is saved after every value of a condition was deleted (CL-04)', function (): void {
    $product = groupProduct($this->category, 'Товар', ['brand' => 'A']);
    $collection = colRules(['categories' => [999999], 'brands' => ['A']]);

    Livewire::test(EditCollection::class, ['record' => $collection->getRouteKey()])->fillForm(['name' => 'Другое'])->call('save')->assertHasNoFormErrors();

    expect($collection->refresh()->rules)->toEqual(['categories' => [], 'brands' => ['A']])
        ->and(app(CollectionScope::class)->apply($query = Product::query()->storefront(), $collection->id))->toBeTrue()
        ->and($query->count())->toBe(0)
        ->and($product->exists)->toBeTrue();
});

it('refuses «Цена до» below «Цена от» in the form and in the saver (CL-04)', function (): void {
    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Цены', 'mode' => 'rules', 'rule_price_from' => '5000', 'rule_price_to' => '100'])
        ->call('create')
        ->assertHasFormErrors(['rule_price_to']);

    expect(fn () => app(CollectionSaver::class)->save(null, ['name' => 'Цены', 'mode' => 'rules', 'rule_price_from' => '5000', 'rule_price_to' => '100']))
        ->toThrow(ValidationException::class)
        ->and(Collection::query()->count())->toBe(0)
        ->and(app(CollectionSaver::class)->save(null, ['name' => 'Ровно', 'mode' => 'rules', 'rule_price_from' => '100', 'rule_price_to' => '100'])->rules)->toEqual(['price_from' => 10000, 'price_to' => 10000]);
});

it('does not list products for a group that could not open the collection (CL-06, CL-25)', function (): void {
    groupProduct($this->category, 'Хит', ['is_featured' => true]);
    $group = CustomerGroup::factory()->create(['visible_sections' => [StorefrontSection::Catalog->value]]);

    $page = Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Проба', 'mode' => 'rules', 'rule_flags' => ['hit'], 'preview_group_id' => $group->id])
        ->call('checkRules');

    expect($page->get('rulesPreview'))->toBe(['Группа не увидит подборку (нет раздела: '.StorefrontSection::Featured->label().').']);
});

it('names the add button of the characteristic rules «Добавить характеристику» (CL-04)', function (): void {
    Livewire::test(CreateCollection::class)
        ->fillForm(['mode' => 'rules'])
        ->assertSee('Добавить характеристику')
        ->assertDontSee('Добавить к характеристики');
});
