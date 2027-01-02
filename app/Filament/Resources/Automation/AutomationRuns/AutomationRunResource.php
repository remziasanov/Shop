<?php

declare(strict_types=1);

namespace App\Filament\Resources\Automation\AutomationRuns;

use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\Automation\AutomationRuns\Pages\ListAutomationRuns;
use App\Filament\Support\EmptyState;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Services\Automation\AutomationFeatures;
use App\Services\Users\PermissionService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * «Интеграции → Журнал правил» (AR-07): codes only, no texts of messages and no customer data. Read only.
 */
class AutomationRunResource extends Resource
{
    protected static ?string $model = AutomationRun::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'automation-journal';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 41;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        $permissions = app(PermissionService::class);

        return app(AutomationFeatures::class)->seen()
            && ($permissions->allowsCurrent('automation_rules.view') || $permissions->allowsCurrent('automation_rules.manage'));
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('integrations.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('automation.rules.journal');
    }

    public static function getModelLabel(): string
    {
        return __('automation.rules.journal');
    }

    public static function getPluralModelLabel(): string
    {
        return __('automation.rules.journal');
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'automation_runs')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('rule:id,name'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label(__('automation.journal.time'))->dateTime(),
                TextColumn::make('rule.name')->label(__('automation.journal.rule')),
                TextColumn::make('event')->label(__('automation.journal.event'))->formatStateUsing(fn (AutomationTrigger $state): string => __('automation.triggers.'.$state->value)),
                TextColumn::make('subject_id')
                    ->label(__('automation.journal.subject'))
                    ->formatStateUsing(fn (int $state, AutomationRun $record): string => __('automation.journal.subjects.'.$record->subject_type).' #'.$state),
                TextColumn::make('result')
                    ->label(__('automation.journal.result'))
                    ->badge()
                    ->state(fn (AutomationRun $record): string => $record->result === null ? __('automation.journal.running') : __('automation.results.'.$record->result->value))
                    ->color(fn (AutomationRun $record): string => match ($record->result) {
                        AutomationRunResult::Done => 'success',
                        AutomationRunResult::Partial => 'warning',
                        AutomationRunResult::Failed => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('details')->label(__('automation.journal.results'))->state(fn (AutomationRun $record): string => self::details($record))->wrap(),
            ])
            ->filters([
                SelectFilter::make('automation_rule_id')
                    ->label(__('automation.journal.rule'))
                    ->options(fn (): array => AutomationRule::query()->orderBy('position')->pluck('name', 'id')->all()),
            ]);
    }

    /** The codes of the journal as words. */
    public static function details(AutomationRun $record): string
    {
        $results = $record->results ?? [];

        if (isset($results['reason'])) {
            $reason = __('automation.reasons.'.$results['reason']);
            $failed = array_map(AutomationRuleResource::conditionLabel(...), (array) ($results['failed'] ?? []));

            return $failed === [] ? $reason : $reason.' ('.implode(', ', $failed).')';
        }

        return implode('; ', array_map(
            fn (array $row): string => __('automation.actions.'.$row['action']).': '.__('automation.codes.'.$row['code']),
            array_values(array_filter($results, 'is_array')),
        ));
    }

    public static function getPages(): array
    {
        return ['index' => ListAutomationRuns::route('/')];
    }
}
