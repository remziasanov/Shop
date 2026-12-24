<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\AdminTable;
use App\Enums\ViewPeriod;
use App\Exceptions\TableViewException;
use App\Models\AdminTableView;
use App\Models\User;
use App\Services\Admin\TableViewPresets;
use App\Services\Admin\TableViewService;
use App\Services\Admin\TableViewStateSanitizer;
use App\Settings\OrderDeskSettings;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * The «Представления» menu of a list page and its `?view=` address (RP-18…RP-23). A view is applied through the ordinary
 * tab, filters, sort and columns of the table, so it never widens what the staff member sees.
 */
trait HasSavedViews
{
    /** The applied view: the code of a ready-made one or the id of a saved one. */
    #[Url(as: 'view')]
    public ?string $tableView = null;

    abstract public function savedViewsTable(): AdminTable;

    /** Runs after the table is built (the trait of the table boots first). */
    public function bootedHasSavedViews(): void
    {
        if (! $this->shouldMountInteractsWithTable || $this->tableView === null) {
            return;
        }

        $state = $this->viewState($this->tableView);

        if ($state === null) {
            $this->tableView = null;

            return;
        }

        // A reload keeps what the staff member has changed since: those values are in the address.
        if (! request()->hasAny(['filters', 'tab', 'sort'])) {
            $this->applyViewState($state);
        }
    }

    /**
     * @return list<ActionGroup>
     */
    protected function savedViewActions(): array
    {
        $user = Auth::user();

        if (! app(OrderDeskSettings::class)->saved_views_enabled || ! $user instanceof User) {
            return [];
        }

        $table = $this->savedViewsTable();
        $views = app(TableViewService::class)->visible($table, $user);
        $groups = [];

        foreach ([
            'presets' => array_map(
                fn (string $code): Action => $this->applyViewAction('view_preset_'.$code, TableViewPresets::label($code), $code),
                array_keys(app(TableViewPresets::class)->visible($table)),
            ),
            'shared' => $views['shared']->map(fn (AdminTableView $view): Action => $this->applyViewAction('view_saved_'.$view->id, $view->name, (string) $view->id))->all(),
            'own' => $views['own']->map(fn (AdminTableView $view): Action => $this->applyViewAction('view_saved_'.$view->id, $view->name, (string) $view->id))->all(),
        ] as $key => $actions) {
            if ($actions !== []) {
                $groups[] = ActionGroup::make($actions)->label(__('table_views.groups.'.$key))->icon(Heroicon::OutlinedChevronRight);
            }
        }

        $groups[] = ActionGroup::make([
            $this->saveViewAction(),
            $this->manageViewsAction(),
            Action::make('view_reset')
                ->label(__('table_views.reset'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->visible(fn (): bool => $this->tableView !== null)
                ->action(fn () => $this->resetTableView()),
        ])->dropdown(false);

        return [
            ActionGroup::make($groups)
                ->label(fn (): string => ($name = $this->appliedViewName()) === null ? __('table_views.button') : __('table_views.button_with', ['name' => $name]))
                ->icon(Heroicon::OutlinedBookmark)
                ->color('gray')
                ->button(),
        ];
    }

    private function applyViewAction(string $name, string $label, string $view): Action
    {
        return Action::make($name)
            ->label($label)
            ->action(function () use ($view): void {
                $state = $this->viewState($view);

                if ($state === null) {
                    return;
                }

                $this->applyViewState($state);
                $this->tableView = $view;
            });
    }

    /**
     * @return array<string, mixed>|null the state of a preset or of a saved view the user may see
     */
    private function viewState(string $view): ?array
    {
        $user = Auth::user();

        if (! app(OrderDeskSettings::class)->saved_views_enabled || ! $user instanceof User) {
            return null;
        }

        if (ctype_digit($view)) {
            return app(TableViewService::class)->find((int) $view, $this->savedViewsTable(), $user)?->state;
        }

        return app(TableViewPresets::class)->visible($this->savedViewsTable())[$view] ?? null;
    }

    private function appliedViewName(): ?string
    {
        $user = Auth::user();

        if ($this->tableView === null || ! $user instanceof User) {
            return null;
        }

        if (ctype_digit($this->tableView)) {
            return app(TableViewService::class)->find((int) $this->tableView, $this->savedViewsTable(), $user)?->name;
        }

        return TableViewPresets::label($this->tableView);
    }

    /**
     * @return list<string>
     */
    private function viewTabs(): array
    {
        return array_map('strval', array_keys($this->getCachedTabs()));
    }

    /**
     * RP-23: replaces the tab, the filters and the sort, clears the search and goes to the first page.
     *
     * @param  array<string, mixed>  $state
     */
    private function applyViewState(array $state): void
    {
        $state = app(TableViewStateSanitizer::class)->sanitize($state, $this->getTable(), $this->viewTabs());

        if ($this->viewTabs() !== []) {
            $this->activeTab = $state['tab'] ?? (string) $this->getDefaultActiveTab();
        }

        $this->getTableFiltersForm()->fill();
        $deferred = $this->getTable()->hasDeferredFilters();
        $filters = ($deferred ? $this->tableDeferredFilters : $this->tableFilters) ?? [];

        foreach ($state['filters'] as $name => $values) {
            if ($name === 'period' && isset($values['preset'])) {
                $values = ViewPeriod::from($values['preset'])->dates();
            }

            foreach ($values as $field => $value) {
                data_set($filters, $name.'.'.$field, $value);
            }
        }

        $this->tableFilters = $filters;

        if ($deferred) {
            $this->tableDeferredFilters = $filters;
        }

        $this->tableSearch = '';
        $this->tableSort = $state['sort'] ?? null;

        if (isset($state['columns'])) {
            $this->applyTableColumnManager(array_map(function (array $column) use ($state): array {
                if ($column['isToggleable']) {
                    $column['isToggled'] = in_array($column['name'], $state['columns'], true);
                }

                return $column;
            }, $this->tableColumns));
        }

        $this->handleTableFilterUpdates();
        $this->resetPage();
    }

    private function resetTableView(): void
    {
        $this->applyViewState([]);
        $this->resetTableColumnManager();
        $this->tableView = null;
    }

    /**
     * What is on screen now. The search is never stored: it may hold a customer's phone or name (RP-22).
     *
     * @return array<string, mixed>
     */
    private function currentViewState(?string $period = null): array
    {
        $filters = $this->tableFilters ?? [];

        if ($period !== null && ViewPeriod::tryFrom($period) !== null) {
            $filters['period'] = ['preset' => $period];
        }

        $state = [
            'tab' => $this->activeTab,
            'filters' => $filters,
            'sort' => $this->tableSort,
            'columns' => array_values(array_map(
                fn (array $column): string => $column['name'],
                array_filter($this->tableColumns, fn (array $column): bool => $column['type'] === 'column' && $column['isToggled']),
            )),
        ];

        return app(TableViewStateSanitizer::class)->sanitize($state, $this->getTable(), $this->viewTabs());
    }

    private function saveViewAction(): Action
    {
        $periodDates = function (): ?array {
            $period = $this->tableFilters['period'] ?? [];

            return filled($period['created_from'] ?? null) || filled($period['created_until'] ?? null) ? $period : null;
        };

        return Action::make('view_save')
            ->label(__('table_views.save'))
            ->icon(Heroicon::OutlinedPlus)
            ->modalHeading(__('table_views.save_heading'))
            ->modalDescription(__('table_views.save_description'))
            ->fillForm(fn (): array => [
                'period' => ViewPeriod::detect($periodDates()['created_from'] ?? null, $periodDates()['created_until'] ?? null)?->value,
                'shared' => false,
            ])
            ->schema([
                TextInput::make('name')->label(__('table_views.name'))->required()->maxLength(TableViewService::NAME_LENGTH),
                Select::make('period')
                    ->label(__('table_views.period.label'))
                    ->options(ViewPeriod::options())
                    ->placeholder(__('table_views.period.exact'))
                    ->visible(fn (): bool => $periodDates() !== null)
                    ->native(false),
                Toggle::make('shared')
                    ->label(__('table_views.shared'))
                    ->visible(fn (): bool => Auth::user() instanceof User && app(TableViewService::class)->canShare(Auth::user())),
            ])
            ->action(function (array $data): void {
                $user = Auth::user();
                abort_unless($user instanceof User && app(OrderDeskSettings::class)->saved_views_enabled, 403);

                try {
                    $view = app(TableViewService::class)->create(
                        $this->savedViewsTable(),
                        $user,
                        (string) $data['name'],
                        $this->currentViewState($data['period'] ?? null),
                        (bool) ($data['shared'] ?? false),
                    );
                } catch (TableViewException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $this->tableView = (string) $view->id;
                $this->refreshViewMenu();

                Notification::make()->success()->title(__('table_views.saved'))->send();
            });
    }

    private function manageViewsAction(): Action
    {
        $canShare = fn (): bool => Auth::user() instanceof User && app(TableViewService::class)->canShare(Auth::user());
        $rows = function (bool $shared): array {
            $user = Auth::user();

            if (! $user instanceof User) {
                return [];
            }

            return app(TableViewService::class)->visible($this->savedViewsTable(), $user)[$shared ? 'shared' : 'own']
                ->map(fn (AdminTableView $view): array => ['id' => $view->id, 'name' => $view->name, 'shared' => false])
                ->all();
        };
        $repeater = fn (string $key): Repeater => Repeater::make($key)
            ->label(__('table_views.groups.'.$key))
            ->addable(false)
            ->reorderableWithButtons()
            ->defaultItems(0);

        return Action::make('view_manage')
            ->label(__('table_views.manage'))
            ->icon(Heroicon::OutlinedCog6Tooth)
            ->modalHeading(__('table_views.manage'))
            ->modalDescription(__('table_views.manage_description'))
            ->fillForm(function () use ($canShare, $rows): array {
                $own = $rows(false);
                $shared = $canShare() ? $rows(true) : [];

                // R8: only what the form showed may be deleted by it.
                return [
                    'own' => $own,
                    'shared' => $shared,
                    'listed_own' => implode(',', array_column($own, 'id')),
                    'listed_shared' => implode(',', array_column($shared, 'id')),
                ];
            })
            ->schema([
                Hidden::make('listed_own'),
                Hidden::make('listed_shared'),
                $repeater('own')->schema([
                    Hidden::make('id'),
                    TextInput::make('name')->label(__('table_views.name'))->required()->maxLength(TableViewService::NAME_LENGTH),
                    Toggle::make('shared')->label(__('table_views.make_shared'))->visible($canShare),
                ]),
                $repeater('shared')->visible($canShare)->schema([
                    Hidden::make('id'),
                    TextInput::make('name')->label(__('table_views.name'))->required()->maxLength(TableViewService::NAME_LENGTH),
                ]),
            ])
            ->action(function (array $data) use ($canShare): void {
                $user = Auth::user();
                abort_unless($user instanceof User && app(OrderDeskSettings::class)->saved_views_enabled, 403);
                $service = app(TableViewService::class);
                $table = $this->savedViewsTable();
                $listed = fn (string $key): array => array_map(intval(...), array_filter(explode(',', (string) ($data[$key] ?? ''))));

                try {
                    // The shared group first, so a view moved there from the personal one is not dropped again.
                    if ($canShare()) {
                        $service->sync($table, $user, true, array_values($data['shared'] ?? []), array_values($listed('listed_shared')));
                    }

                    $service->sync($table, $user, false, array_values($data['own'] ?? []), array_values($listed('listed_own')));
                } catch (TableViewException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                if ($this->tableView !== null && ctype_digit($this->tableView) && $service->find((int) $this->tableView, $table, $user) === null) {
                    $this->tableView = null;
                }

                $this->refreshViewMenu();

                Notification::make()->success()->title(__('table_views.saved'))->send();
            });
    }

    /** The header actions were built before the change: build them again. */
    private function refreshViewMenu(): void
    {
        $this->cachedHeaderActions = [];
        $this->cacheInteractsWithHeaderActions();
    }
}
