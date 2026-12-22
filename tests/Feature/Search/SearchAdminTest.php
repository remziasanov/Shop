<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Filament\Pages\SearchCluster;
use App\Filament\Resources\SearchMisses\Pages\ListSearchMisses;
use App\Filament\Resources\SearchMisses\SearchMissResource;
use App\Filament\Resources\SearchSynonyms\Pages\CreateSearchSynonym;
use App\Filament\Resources\SearchSynonyms\Pages\EditSearchSynonym;
use App\Filament\Resources\SearchSynonyms\Pages\ListSearchSynonyms;
use App\Filament\Resources\SearchSynonyms\SearchSynonymResource;
use App\Models\AdminAuditEntry;
use App\Models\SearchMiss;
use App\Models\SearchSynonym;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

/** @return list<string> */
function allSearchRights(): array
{
    return [
        'search_synonyms.view', 'search_synonyms.create', 'search_synonyms.update', 'search_synonyms.delete',
        'search_misses.view', 'search_misses.delete',
    ];
}

it('forbids the pages and hides the menu without the rights (NF-65)', function (): void {
    $this->actingAs(staffWith(['products.view']));

    foreach ([SearchSynonymResource::getUrl(), SearchSynonymResource::getUrl('create'), SearchMissResource::getUrl(), SearchCluster::getUrl()] as $url) {
        $this->get($url)->assertForbidden();
    }

    expect(SearchCluster::shouldRegisterNavigation())->toBeFalse();
});

it('opens each tab only with its own right (NF-65)', function (): void {
    $this->actingAs(staffWith(['search_misses.view']));

    $this->get(SearchMissResource::getUrl())->assertOk()->assertSee(__('search_admin.misses.tab'));
    $this->get(SearchSynonymResource::getUrl())->assertForbidden();
    expect(SearchCluster::shouldRegisterNavigation())->toBeTrue();

    SearchMiss::factory()->create();
    Livewire::test(ListSearchMisses::class)->assertActionHidden('clear');
    expect(SearchMiss::query()->count())->toBe(1)
        ->and(AdminAuditEntry::query()->count())->toBe(0);
});

it('creates, edits, disables and deletes a group and writes the journal (SR-01, SR-02)', function (): void {
    $this->actingAs(staffWith(allSearchRights()));

    Livewire::test(CreateSearchSynonym::class)
        ->fillForm(['words' => ['Толстовка', 'худи'], 'is_active' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $group = SearchSynonym::query()->sole();
    expect($group->words)->toBe(['толстовка', 'худи']);

    Livewire::test(EditSearchSynonym::class, ['record' => $group->getRouteKey()])
        ->fillForm(['words' => ['толстовка', 'худи', 'свитшот']])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($group->refresh()->words)->toHaveCount(3);

    Livewire::test(ListSearchSynonyms::class)
        ->assertCanSeeTableRecords([$group])
        ->call('updateTableColumnState', 'is_active', (string) $group->id, false);
    expect($group->refresh()->is_active)->toBeFalse();

    Livewire::test(ListSearchSynonyms::class)->callAction(TestAction::make('delete')->table($group));
    expect(SearchSynonym::query()->count())->toBe(0);

    $other = SearchSynonym::factory()->create();
    Livewire::test(ListSearchSynonyms::class)->selectTableRecords([$other])->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    $actions = AdminAuditEntry::query()->pluck('action')->map(fn ($action): string => $action instanceof AuditAction ? $action->value : (string) $action)->all();
    expect(array_count_values($actions))->toMatchArray([
        'search_synonym.created' => 1, 'search_synonym.updated' => 2, 'search_synonym.deleted' => 2,
    ]);
});

it('shows the rules of a group in the form (SR-01)', function (): void {
    $this->actingAs(staffWith(allSearchRights()));
    SearchSynonym::factory()->create(['words' => ['толстовка', 'худи']]);

    foreach ([['один'], ['худи', 'свитшот'], ['раз два три четыре', 'слово']] as $words) {
        Livewire::test(CreateSearchSynonym::class)->fillForm(['words' => $words])->call('create')->assertHasFormErrors(['words']);
    }

    expect(SearchSynonym::query()->count())->toBe(1);
});

it('does not let a viewer change groups (NF-65)', function (): void {
    $this->actingAs(staffWith(['search_synonyms.view']));
    $group = SearchSynonym::factory()->create();

    $this->get(SearchSynonymResource::getUrl('create'))->assertForbidden();
    $this->get(SearchSynonymResource::getUrl('edit', ['record' => $group]))->assertForbidden();
    Livewire::test(ListSearchSynonyms::class)->assertActionHidden(TestAction::make('delete')->table($group));
});

it('lists the misses by count, creates a group from one, deletes and clears them (SR-06)', function (): void {
    $this->actingAs(staffWith(allSearchRights()));
    $rare = SearchMiss::factory()->create(['query' => 'редкий', 'hits' => 1]);
    $often = SearchMiss::factory()->create(['query' => 'частый', 'hits' => 9]);
    $third = SearchMiss::factory()->create(['query' => 'третий', 'hits' => 5]);

    $list = Livewire::test(ListSearchMisses::class)->assertCanSeeTableRecords([$often, $third, $rare], inOrder: true);
    $list->assertActionHasUrl(TestAction::make('add_synonym')->table($often), SearchSynonymResource::getUrl('create', ['word' => 'частый']));
    Livewire::withQueryParams(['word' => 'частый'])->test(CreateSearchSynonym::class)->assertFormSet(['words' => ['частый']]);

    Livewire::test(ListSearchMisses::class)->callAction(TestAction::make('delete')->table($rare));
    expect(SearchMiss::query()->count())->toBe(2);

    Livewire::test(ListSearchMisses::class)->selectTableRecords([$third])->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());
    expect(SearchMiss::query()->count())->toBe(1);

    Livewire::test(ListSearchMisses::class)->callAction('clear');
    expect(SearchMiss::query()->count())->toBe(0);

    $entry = AdminAuditEntry::query()->where('action', AuditAction::SearchMissesCleared->value)->sole();
    expect($entry->data)->toBe(['rows' => 1])->and($entry->user_id)->toBe(auth()->id());
});
