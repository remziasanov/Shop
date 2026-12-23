<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\ViewPeriod;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * RP-22: a view state is checked against the filters and columns the table offers right now, both when it is saved and
 * when it is applied. Unknown keys and invalid values are dropped, so a renamed filter or enum value, or a filter of a
 * switched-off feature, never breaks a view and never reaches a query.
 */
final class TableViewStateSanitizer
{
    /** Filters with their own form: filter => field => kind (`date` or the maximum length of a text). */
    private const SCHEMA_FILTERS = [
        'period' => ['created_from' => 'date', 'created_until' => 'date'],
        'campaign' => ['campaign' => 100],
        'price' => ['from' => 20, 'to' => 20],
    ];

    /**
     * @param  array<array-key, mixed>  $state
     * @param  list<string>  $tabs  keys of the tabs of the list
     * @return array{tab?: string, filters: array<string, array<string, mixed>>, sort?: string, columns?: list<string>}
     */
    public function sanitize(array $state, Table $table, array $tabs): array
    {
        $clean = ['filters' => []];

        if (is_string($state['tab'] ?? null) && in_array($state['tab'], $tabs, true)) {
            $clean['tab'] = $state['tab'];
        }

        $filters = $table->getFilters();

        foreach (is_array($state['filters'] ?? null) ? $state['filters'] : [] as $name => $data) {
            $filter = $filters[$name] ?? null;

            if ($filter === null || ! is_array($data)) {
                continue;
            }

            $values = $this->filterValues($filter, $data);

            if ($values !== []) {
                $clean['filters'][(string) $name] = $values;
            }
        }

        if (is_string($state['sort'] ?? null)) {
            [$column, $direction] = array_pad(explode(':', $state['sort'], 2), 2, 'asc');

            if (in_array($direction, ['asc', 'desc'], true) && $table->getSortableVisibleColumn($column) !== null) {
                $clean['sort'] = $column.':'.$direction;
            }
        }

        if (is_array($state['columns'] ?? null)) {
            $known = array_keys($table->getColumns());
            $clean['columns'] = array_values(array_intersect($known, array_filter($state['columns'], 'is_string')));
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function filterValues(BaseFilter $filter, array $data): array
    {
        $name = $filter->getName();

        if ($filter instanceof TernaryFilter) {
            $value = $data['value'] ?? null;

            return in_array($value, ['0', '1', 0, 1, true, false], true) ? ['value' => (string) (int) $value] : [];
        }

        if ($filter instanceof SelectFilter) {
            $options = array_map('strval', array_keys($filter->getOptions()));
            $known = fn (mixed $value): bool => (is_string($value) || is_int($value)) && in_array((string) $value, $options, true);

            if ($filter->isMultiple()) {
                $values = array_values(array_filter((array) ($data['values'] ?? []), $known));

                return $values === [] ? [] : ['values' => array_map('strval', $values)];
            }

            return $known($data['value'] ?? null) ? ['value' => (string) $data['value']] : [];
        }

        if ($name === 'period' && ViewPeriod::tryFrom((string) (is_string($data['preset'] ?? null) ? $data['preset'] : '')) !== null) {
            return ['preset' => $data['preset']];
        }

        if (isset(self::SCHEMA_FILTERS[$name])) {
            $values = [];

            foreach (self::SCHEMA_FILTERS[$name] as $field => $kind) {
                $value = $data[$field] ?? null;

                if (! is_string($value) || trim($value) === '') {
                    continue;
                }

                if ($kind === 'date') {
                    $value = $this->date($value);
                } elseif (mb_strlen($value) > $kind) {
                    $value = null;
                }

                if ($value !== null) {
                    $values[$field] = $value;
                }
            }

            return $values;
        }

        // The remaining filters of these tables are switches.
        return $filter instanceof Filter && ($data['isActive'] ?? false) ? ['isActive' => true] : [];
    }

    private function date(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }
}
