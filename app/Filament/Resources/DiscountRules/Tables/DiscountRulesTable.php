<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Tables;

use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Filament\Resources\DiscountRules\Support\DiscountRuleSummary;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\User;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Discounts\DiscountRuleStats;
use App\Services\Discounts\TogetherFeature;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use WeakMap;

/**
 * DS-23: the rules in the order they are calculated, with the orders and discount of the last 30 days.
 */
final class DiscountRulesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['targets', 'groups'])->withExists('orderDiscounts'))
            ->columns([
                TextColumn::make('name')->label(__('discounts.admin.fields.name'))->weight('bold')->searchable()->wrap(),
                TextColumn::make('type')->label(__('discounts.admin.fields.value'))
                    ->state(fn (DiscountRule $record): string => DiscountRuleSummary::value($record))
                    ->description(fn (DiscountRule $record): string => $record->type->label()),
                TextColumn::make('scope')->label(__('discounts.admin.fields.scope'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::scope($record))->wrap(),
                TextColumn::make('conditions')->label(__('discounts.admin.sections.conditions'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::conditions($record))->wrap()->toggleable(),
                TextColumn::make('groups_text')->label(__('discounts.admin.fields.groups'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::groups($record))->wrap()->toggleable(),
                TextColumn::make('channels_text')->label(__('discounts.admin.fields.channels'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::channels($record))->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('period')->label(__('discounts.admin.fields.period'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::period($record))->wrap(),
                TextColumn::make('priority')->label(__('discounts.admin.fields.priority'))->sortable(),
                TextColumn::make('status')->label(__('discounts.admin.fields.status'))->badge()
                    ->state(fn (DiscountRule $record): string => DiscountRuleSummary::status($record))
                    ->color(fn (DiscountRule $record): string => match (DiscountRuleSummary::statusKey($record)) {
                        'running' => 'success', 'scheduled' => 'info', 'draft' => 'gray', default => 'warning',
                    }),
                IconColumn::make('stackable')->label(__('discounts.admin.short.stackable'))->boolean(),
                IconColumn::make('combines_with_promo')->label(__('discounts.admin.short.combines'))->boolean(),
                TextColumn::make('stats')->label(__('discounts.admin.fields.stats30'))
                    ->state(fn (DiscountRule $record, $livewire): string => self::stats30($record, $livewire)),
                // BT-11: the discounted units of «Купите вместе» rules.
                TextColumn::make('pairs')->label(__('discounts.admin.fields.pairs30'))
                    ->visible(fn (): bool => app(TogetherFeature::class)->enabled())
                    ->state(fn (DiscountRule $record, $livewire): string => $record->type === DiscountRuleType::Together
                        ? (string) (self::statsRow($record, $livewire)['units'] ?? 0) : '—'),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('discounts.admin.fields.type'))->options(fn (): array => DiscountRuleType::options(app(TogetherFeature::class)->enabled())),
                SelectFilter::make('status')->label(__('discounts.admin.fields.status'))
                    ->options(collect(['draft', 'scheduled', 'running', 'finished', 'archived'])->mapWithKeys(fn (string $s): array => [$s => __('discounts.admin.statuses.'.$s)])->all())
                    ->query(fn (Builder $query, array $data): Builder => self::filterStatus($query, $data['value'] ?? null)),
                SelectFilter::make('group')->label(__('discounts.admin.fields.groups'))
                    ->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->whereHas('groups', fn (Builder $q) => $q->whereKey((int) $data['value']))),
                SelectFilter::make('channel')->label(__('discounts.admin.fields.channels'))
                    ->options(collect(OrderChannel::cases())->mapWithKeys(fn (OrderChannel $c): array => [$c->value => $c->label()])->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->where(fn (Builder $q) => $q->whereNull('channels')->orWhereJsonContains('channels', $data['value']))),
                Filter::make('archived')->label(__('discounts.admin.statuses.archived'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('archived_at')),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::duplicateAction(),
                self::toggleAction(),
                self::archiveAction(),
                self::deleteAction(),
            ])
            ->defaultSort('priority');
    }

    private static function filterStatus(Builder $query, ?string $status): Builder
    {
        $now = now();

        return match ($status) {
            'draft' => $query->whereNull('archived_at')->where('is_active', false),
            'scheduled' => $query->whereNull('archived_at')->where('is_active', true)->where('starts_at', '>', $now),
            'running' => $query->scopes(['effective']),
            'finished' => $query->whereNull('archived_at')->where('is_active', true)->where('ends_at', '<', $now),
            'archived' => $query->whereNotNull('archived_at'),
            default => $query,
        };
    }

    /** One statistics query for the whole page of the list. */
    private static function stats30(DiscountRule $record, object $livewire): string
    {
        $row = self::statsRow($record, $livewire);

        return $row['orders'].' / '.Money::format($row['discount']);
    }

    /** @return array{orders: int, discount: int, units?: int} */
    private static function statsRow(DiscountRule $record, object $livewire): array
    {
        static $cache = new WeakMap;

        if (! isset($cache[$livewire]) || ! array_key_exists($record->id, $cache[$livewire])) {
            $ids = array_map(fn (DiscountRule $rule): int => (int) $rule->id, collect($livewire->getTableRecords()->all())->all());
            $stats = app(DiscountRuleStats::class)->since($ids, now()->subDays(29));
            $rows = [];

            foreach ($ids as $id) {
                $rows[$id] = $stats[$id] ?? ['orders' => 0, 'discount' => 0];
            }

            $cache[$livewire] = $rows;
        }

        return $cache[$livewire][$record->id] ?? ['orders' => 0, 'discount' => 0];
    }

    public static function duplicateAction(): Action
    {
        return Action::make('duplicate')
            ->label(__('discounts.admin.actions.duplicate'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            // BT-01: no new «together» rule while the feature does not work.
            ->visible(fn (DiscountRule $record): bool => Gate::allows('create', DiscountRule::class)
                && ($record->type !== DiscountRuleType::Together || app(TogetherFeature::class)->enabled()))
            ->action(function (DiscountRule $record): void {
                abort_unless(Gate::allows('create', DiscountRule::class), 403);
                $copy = app(DiscountRuleSaver::class)->duplicate($record, self::actor());
                Notification::make()->success()->title(__('discounts.admin.messages.duplicated', ['name' => $copy->name]))->send();
            });
    }

    public static function toggleAction(): Action
    {
        return Action::make('toggle')
            ->label(fn (DiscountRule $record): string => __($record->is_active ? 'discounts.admin.actions.disable' : 'discounts.admin.actions.enable'))
            ->icon(fn (DiscountRule $record): string => $record->is_active ? 'heroicon-o-pause' : 'heroicon-o-play')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (DiscountRule $record): bool => $record->archived_at === null && Gate::allows('update', $record))
            ->action(function (DiscountRule $record): void {
                abort_unless(Gate::allows('update', $record), 403);

                try {
                    app(DiscountRuleSaver::class)->setActive($record, ! $record->is_active, self::actor());
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title((string) collect($e->errors())->flatten()->first())->send();
                }
            });
    }

    public static function archiveAction(): Action
    {
        return Action::make('archive')
            ->label(__('discounts.admin.actions.archive'))
            ->icon('heroicon-o-archive-box')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.promo.discount_archive'))
            ->visible(fn (DiscountRule $record): bool => $record->archived_at === null && Gate::allows('update', $record))
            ->action(function (DiscountRule $record): void {
                abort_unless(Gate::allows('update', $record), 403);
                app(DiscountRuleSaver::class)->archive($record, self::actor());
            });
    }

    public static function deleteAction(): Action
    {
        return Action::make('delete')
            ->label(__('discounts.admin.actions.delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.promo.discount_delete'))
            ->visible(fn (DiscountRule $record): bool => Gate::allows('delete', $record))
            ->action(function (DiscountRule $record): void {
                abort_unless(Gate::allows('delete', $record), 403);
                app(DiscountRuleSaver::class)->delete($record, self::actor());
                Notification::make()->success()->title(__('discounts.admin.messages.deleted'))->send();
            });
    }

    private static function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
