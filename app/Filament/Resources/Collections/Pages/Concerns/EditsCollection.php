<?php

declare(strict_types=1);

namespace App\Filament\Resources\Collections\Pages\Concerns;

use App\Enums\BlockPlace;
use App\Enums\StorefrontSection;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\User;
use App\Services\Access\AccessSet;
use App\Services\Access\CatalogAccess;
use App\Services\Collections\CollectionRules;
use App\Services\Collections\Collections;
use App\Services\Collections\CollectionSaver;
use App\Services\Users\PermissionService;

/**
 * Shared by the create and edit pages of a collection: the block fields and «Проверить правила» (CL-25).
 */
trait EditsCollection
{
    /** @var list<string> lines of the rules check */
    public array $rulesPreview = [];

    /**
     * @return array<string, BlockPlace>
     */
    protected function blockFields(): array
    {
        return ['blocks_top' => BlockPlace::CollectionTop, 'blocks_bottom' => BlockPlace::CollectionBottom];
    }

    /**
     * CL-25: what the unsaved rules would list for the chosen group; nothing is saved.
     */
    public function checkRules(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PermissionService::class)->allows($user, 'collections.view'), 403);

        $state = (array) $this->form->getRawState();
        $rules = CollectionRules::fromForm($state);

        if (! $rules->isSufficient()) {
            $this->rulesPreview = [__('collections.admin.check_empty')];

            return;
        }

        $access = app(CatalogAccess::class);
        $group = CustomerGroup::query()->find((int) ($state['preview_group_id'] ?? 0)) ?? $access->guestGroup();
        $groupAccess = $access->for($group);
        $missing = $this->missingFor($rules, $groupAccess);

        // CL-06: a group lacking what a condition needs gets 404, so no products are listed for it.
        if ($missing !== []) {
            $this->rulesPreview = [__('collections.admin.check_hidden', ['sections' => implode(', ', $missing)])];

            return;
        }

        $result = app(Collections::class)->preview($rules, $groupAccess);

        $this->rulesPreview = [__('collections.admin.check_result', ['count' => $result['count']]), ...$result['names']];
    }

    /**
     * @return list<string> names of the sections (or prices) the group lacks for these rules
     */
    private function missingFor(CollectionRules $rules, AccessSet $access): array
    {
        $missing = [];

        foreach ([StorefrontSection::Catalog, ...$rules->sections()] as $section) {
            if (! $access->allowsSection($section)) {
                $missing[] = $section->label();
            }
        }

        if ($rules->needsPrices() && ! $access->showsPrices()) {
            $missing[] = __('collections.admin.prices');
        }

        return $missing;
    }

    /**
     * The virtual fields of the form filled from the stored collection; deleted values are left out (the warning
     * names them).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function fillCollection(Collection $record, array $data): array
    {
        $rules = app(CollectionSaver::class)->checked(CollectionRules::fromArray($record->rules));

        return array_merge($data, $rules->toForm(), [
            'product_ids' => $record->products()->whereNull('products.deleted_at')->pluck('products.id')->map(fn ($id): int => (int) $id)->all(),
            'preview_group_id' => app(CatalogAccess::class)->guestGroup()->id,
            'new_image' => null,
            'remove_image' => false,
        ]);
    }
}
