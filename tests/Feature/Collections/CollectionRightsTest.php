<?php

declare(strict_types=1);

use App\Filament\Resources\Collections\Pages\EditCollection;
use App\Filament\Resources\Collections\Pages\ListCollections;
use App\Models\Category;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/** CL-28, review of PR #86 (R8): what the server refuses regardless of the buttons on the page. */
beforeEach(function (): void {
    Cache::flush();
    Storage::fake('public');
    Storage::fake('local');
    colEnable();
    $this->category = Category::factory()->create(['name' => 'Обувь', 'slug' => 'obuv']);
});

it('does not let a view-only user reorder the list (CL-26)', function (): void {
    $a = colManual([], ['name' => 'А', 'sort_order' => 1]);
    $b = colManual([], ['name' => 'Б', 'sort_order' => 2]);
    $this->actingAs(staffWith(['dashboard.view', 'collections.view']));

    Livewire::test(ListCollections::class)->call('reorderTable', [(string) $b->id, (string) $a->id]);

    expect(Collection::query()->orderBy('id')->pluck('sort_order')->all())->toBe([1, 2]);
});

it('refuses «Проверить правила» without the rights (CL-25, CL-26)', function (): void {
    $collection = colRules(['brands' => ['A']]);
    groupProduct($this->category, 'Товар', ['brand' => 'A']);
    $this->actingAs(staffWith(['dashboard.view', 'collections.view']));

    // Without `collections.update` the edit page, and so the action, is not available.
    $this->get('/admin/collections/'.$collection->id.'/edit')->assertForbidden();
    Livewire::test(EditCollection::class, ['record' => $collection->id])->assertForbidden();

    $this->actingAs(staffWith(['dashboard.view']));
    Livewire::test(EditCollection::class, ['record' => $collection->id])->assertForbidden();
    $this->get('/admin/collections/create')->assertForbidden();
});

it('ignores forged Livewire state of the stored rules and image on the edit page (CL-24, NF-101)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    groupProduct($this->category, 'Товар', ['brand' => 'A']);
    $collection = colRules(['brands' => ['A']]);

    Livewire::test(EditCollection::class, ['record' => $collection->id])
        ->set('data.image_path', 'products/1/evil.webp')
        ->set('data.rules', ['brands' => ['evil']])
        ->set('data.period_announced', 'ended')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($collection->refresh()->rules)->toBe(['brands' => ['A']])
        ->and($collection->image_path)->toBeNull()
        ->and($collection->period_announced)->toBeNull();
});

it('neither lists nor counts a soft-deleted product of a manual collection (CL-03, CL-28)', function (): void {
    $kept = groupProduct($this->category, 'Остался');
    $deleted = groupProduct($this->category, 'Удалён');
    $collection = colManual([$kept->id, $deleted->id], ['name' => 'Выбор', 'slug' => 'vybor']);
    $deleted->delete();

    expect(colListed($collection, ['Остался', 'Удалён']))->toBe(['Остался']);
    $this->get('/collections')->assertOk()->assertSee('1 товар')->assertDontSee('2 товара');
});
