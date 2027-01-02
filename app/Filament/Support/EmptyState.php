<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Arr;

/**
 * HN-12: the empty state of an admin table. The texts are `help_lists.<list id>.heading|description`; when the list is
 * empty because of a search or a filter, «Ничего не найдено» is shown instead. Texts and state only, no queries.
 */
final class EmptyState
{
    /**
     * @param  array<int, Action>  $actions  the first actions of the list; each hides itself from who may not run it
     * @param  array<string, Closure(array<string, mixed>): bool>  $narrows  for filters that have a default value: says
     *                                                                       whether the state narrows the list further
     */
    public static function apply(Table $table, string $id, array $actions = [], array $narrows = []): Table
    {
        $narrowed = fn (HasTable $livewire, Table $table): bool => self::isNarrowed($livewire, $table, $narrows);

        return $table
            ->emptyStateHeading(fn (HasTable $livewire, Table $table): string => __($narrowed($livewire, $table)
                ? 'help_lists.nothing_found.heading'
                : "help_lists.{$id}.heading"))
            ->emptyStateDescription(fn (HasTable $livewire, Table $table): string => __($narrowed($livewire, $table)
                ? 'help_lists.nothing_found.description'
                : "help_lists.{$id}.description"))
            ->emptyStateIcon(fn (HasTable $livewire, Table $table): Heroicon => $narrowed($livewire, $table)
                ? Heroicon::OutlinedMagnifyingGlass
                : Heroicon::OutlinedInbox)
            ->emptyStateActions($actions);
    }

    /**
     * @param  array<string, Closure(array<string, mixed>): bool>  $narrows
     */
    private static function isNarrowed(HasTable $livewire, Table $table, array $narrows): bool
    {
        if ($livewire->hasTableSearch() || array_filter(Arr::dot((array) data_get($livewire, 'tableColumnSearches')), filled(...)) !== []) {
            return true;
        }

        foreach ($table->getFilters() as $name => $filter) {
            $state = $livewire->getTableFilterState($name) ?? [];

            if (isset($narrows[$name])) {
                if ($narrows[$name]($state)) {
                    return true;
                }

                continue;
            }

            // Date ranges have no indicator, so the state is read too.
            $values = array_filter(Arr::dot($state), fn (mixed $value): bool => ! in_array($value, [null, '', false, []], true));

            if ($values !== [] || $filter->getActiveCount() > 0) {
                return true;
            }
        }

        return false;
    }
}
