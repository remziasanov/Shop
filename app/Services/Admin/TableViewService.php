<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\AdminTable;
use App\Exceptions\TableViewException;
use App\Models\AdminTableView;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * RP-21: personal and shared views of the admin tables. A personal view is read and changed by its owner only; shared
 * views are read by everyone who sees the table and changed with `table_views.manage`. Every write checks both here.
 */
final class TableViewService
{
    public const LIMIT = 20;

    public const NAME_LENGTH = 60;

    public const STATE_BYTES = 8192;

    public function __construct(private readonly PermissionService $permissions) {}

    public function canShare(User $user): bool
    {
        return $this->permissions->allows($user, 'table_views.manage');
    }

    /**
     * @return array{shared: Collection<int, AdminTableView>, own: Collection<int, AdminTableView>}
     */
    public function visible(AdminTable $table, User $user): array
    {
        $views = AdminTableView::query()
            ->where('table_key', $table->value)
            ->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return [
            'shared' => $views->whereNull('user_id')->values(),
            'own' => $views->whereNotNull('user_id')->values(),
        ];
    }

    /** A view the user may apply, or null (someone else's, deleted, another table). */
    public function find(int $id, AdminTable $table, User $user): ?AdminTableView
    {
        return AdminTableView::query()
            ->whereKey($id)
            ->where('table_key', $table->value)
            ->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $state  already sanitized against the table
     *
     * @throws TableViewException
     * @throws AuthorizationException
     */
    public function create(AdminTable $table, User $user, string $name, array $state, bool $shared): AdminTableView
    {
        $this->assertTableAccess($table, $user);

        if ($shared && ! $this->canShare($user)) {
            throw new AuthorizationException;
        }

        if (strlen((string) json_encode($state, JSON_UNESCAPED_UNICODE)) > self::STATE_BYTES) {
            throw new TableViewException(__('table_views.errors.too_big'));
        }

        return DB::transaction(function () use ($table, $user, $name, $state, $shared): AdminTableView {
            $group = $this->group($table, $shared ? null : $user->id)->lockForUpdate()->get();

            if ($group->count() >= self::LIMIT) {
                throw new TableViewException(__('table_views.errors.limit', ['count' => self::LIMIT]));
            }

            $name = $this->name($name, $group->pluck('name')->all());

            return AdminTableView::query()->create([
                'table_key' => $table,
                'user_id' => $shared ? null : $user->id,
                'name' => $name,
                'state' => $state,
                'position' => (int) $group->max('position') + 1,
            ]);
        });
    }

    /**
     * The «Управлять…» form: the listed views of the group (own or shared) become the given rows. A listed view without
     * a row is deleted, the order of the rows is the order of the views; `shared` moves a personal view to the shared
     * group (needs the permission). A view the form did not list (created meanwhile) is left as it is.
     *
     * @param  list<array{id: int, name: string, shared?: bool}>  $rows
     * @param  list<int>  $listed  ids the form showed when it was opened
     *
     * @throws TableViewException
     * @throws AuthorizationException
     */
    public function sync(AdminTable $table, User $user, bool $shared, array $rows, array $listed): void
    {
        $this->assertTableAccess($table, $user);

        if ($shared && ! $this->canShare($user)) {
            throw new AuthorizationException;
        }

        $owner = $shared ? null : $user->id;

        DB::transaction(function () use ($table, $user, $owner, $rows, $listed): void {
            $existing = $this->group($table, $owner)->lockForUpdate()->get()->keyBy('id');
            $kept = [];

            foreach ($rows as $row) {
                $view = $existing->get((int) $row['id']);

                // A row of another group or a view deleted meanwhile is ignored.
                if ($view !== null) {
                    $kept[$view->id] = $row;
                }
            }

            foreach ($existing->keys()->intersect($listed)->diff(array_keys($kept)) as $id) {
                $existing[$id]->delete();
            }

            // The names of the views the form did not show stay taken.
            $names = $existing->except([...array_keys($kept), ...$listed])->pluck('name')->all();
            $position = 0;

            foreach ($kept as $id => $row) {
                /** @var AdminTableView $view */
                $view = $existing[$id];
                $share = $owner !== null && ($row['shared'] ?? false) === true;

                if ($share) {
                    if (! $this->canShare($user)) {
                        throw new AuthorizationException;
                    }

                    $others = $this->group($table, null)->lockForUpdate()->get();

                    if ($others->count() >= self::LIMIT) {
                        throw new TableViewException(__('table_views.errors.limit', ['count' => self::LIMIT]));
                    }

                    $view->fill(['name' => $this->name($row['name'], $others->pluck('name')->all()), 'user_id' => null, 'position' => (int) $others->max('position') + 1])->save();

                    continue;
                }

                $name = $this->name($row['name'], $names);
                $names[] = $name;
                $view->fill(['name' => $name, 'position' => ++$position])->save();
            }
        });
    }

    private function assertTableAccess(AdminTable $table, User $user): void
    {
        $model = match ($table) {
            AdminTable::Orders => Order::class,
            AdminTable::Products => Product::class,
        };

        if (! Gate::forUser($user)->allows('viewAny', $model)) {
            throw new AuthorizationException;
        }
    }

    /**
     * @return Builder<AdminTableView>
     */
    private function group(AdminTable $table, ?int $owner): Builder
    {
        return AdminTableView::query()
            ->where('table_key', $table->value)
            ->where(fn (Builder $query) => $owner === null ? $query->whereNull('user_id') : $query->where('user_id', $owner));
    }

    /**
     * @param  array<array-key, mixed>  $taken  names already used in the group
     *
     * @throws TableViewException
     */
    private function name(string $name, array $taken): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > self::NAME_LENGTH) {
            throw new TableViewException(__('table_views.errors.name', ['count' => self::NAME_LENGTH]));
        }

        if (in_array(mb_strtolower($name), array_map(fn (mixed $value): string => mb_strtolower((string) $value), $taken), true)) {
            throw new TableViewException(__('table_views.errors.duplicate', ['name' => $name]));
        }

        return $name;
    }
}
