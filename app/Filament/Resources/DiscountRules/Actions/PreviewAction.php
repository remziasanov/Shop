<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Actions;

use App\Enums\OrderChannel;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\User;
use App\Services\Discounts\DiscountRulePreview;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderItemSearch;
use App\Services\Users\PermissionService;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * DS-24: «Проверить на корзине». A modal with a sample cart; the result follows every change and nothing is saved.
 */
final class PreviewAction
{
    /**
     * @param  Closure(): (array{state: array<string, mixed>, record: DiscountRule|null}|null)|null  $draft  the unsaved form of the page
     */
    public static function make(?Closure $draft = null): Action
    {
        return Action::make('preview')
            ->label(__('discounts.preview.action'))
            ->icon('heroicon-o-calculator')
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('viewAny', DiscountRule::class))
            ->modalHeading(__('discounts.preview.action'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('discounts.preview.close'))
            ->modalWidth('5xl')
            ->fillForm(fn (): array => [
                'items' => [['unit' => null, 'qty' => 1]],
                'group_id' => CustomerGroup::guest()->id,
                'channel' => OrderChannel::Web->value,
                'at' => now()->format('Y-m-d H:i:s'),
                'code' => null,
            ])
            ->schema([
                Repeater::make('items')
                    ->label(__('discounts.preview.items'))
                    ->addActionLabel(__('discounts.preview.add'))
                    ->columns(3)
                    ->defaultItems(1)
                    ->schema([
                        Select::make('unit')
                            ->label(__('discounts.preview.product'))
                            ->searchable()
                            ->live()
                            ->columnSpan(2)
                            ->getSearchResultsUsing(fn (string $search): array => app(OrderItemSearch::class)->options($search))
                            ->getOptionLabelUsing(function (?string $value): ?string {
                                $parsed = OrderItemSearch::parse((string) $value);

                                return $parsed === null ? null : app(OrderEditor::class)->describeUnit($parsed[0], $parsed[1])['name'] ?? null;
                            }),
                        TextInput::make('qty')->label(__('discounts.preview.qty'))->numeric()->integer()->minValue(1)->live(onBlur: true),
                    ]),
                Grid::make(['default' => 1, 'md' => 4])->schema([
                    Select::make('group_id')->label(__('discounts.preview.group'))->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all())->native(false)->live(),
                    Select::make('channel')->label(__('discounts.preview.channel'))->options(collect(OrderChannel::cases())->mapWithKeys(fn (OrderChannel $c): array => [$c->value => $c->label()])->all())->native(false)->live(),
                    DateTimePicker::make('at')->label(__('discounts.preview.at'))->helperText(__('discounts.preview.hints.at'))->seconds(false)->live(onBlur: true),
                    TextInput::make('code')->label(__('discounts.preview.code'))->helperText(__('discounts.preview.hints.code'))->maxLength(64)->live(onBlur: true),
                ]),
                View::make('filament.discounts.preview-result')->viewData(fn (Get $get): array => self::result($get, $draft)),
            ]);
    }

    /**
     * @param  Closure(): (array{state: array<string, mixed>, record: DiscountRule|null}|null)|null  $draft
     * @return array{result: array<string, mixed>|null, error: string|null}
     */
    private static function result(Get $get, ?Closure $draft): array
    {
        abort_unless(Gate::allows('viewAny', DiscountRule::class), 403);
        $user = Auth::user();
        $rule = null;
        $error = null;
        $form = $draft === null ? null : $draft();

        if ($form !== null) {
            try {
                $rule = app(DiscountRuleSaver::class)->draft($form['state'], $form['record']);
            } catch (ValidationException $e) {
                $error = __('discounts.preview.draft_invalid', ['reason' => collect($e->errors())->flatten()->first()]);
            }
        }

        try {
            $at = CarbonImmutable::parse((string) ($get('at') ?: 'now'));
        } catch (Throwable) {
            $at = CarbonImmutable::now();
        }

        $items = array_values(array_filter((array) $get('items'), fn (mixed $row): bool => is_array($row) && filled($row['unit'] ?? null)));

        return [
            'error' => $error,
            'result' => app(DiscountRulePreview::class)->run(
                array_map(fn (array $row): array => ['unit' => (string) $row['unit'], 'qty' => (int) ($row['qty'] ?? 1)], $items),
                (int) $get('group_id'),
                OrderChannel::tryFrom((string) $get('channel')) ?? OrderChannel::Web,
                $at,
                $get('code'),
                $rule,
                $user instanceof User && app(PermissionService::class)->allows($user, 'reports.margin'),
            ),
        ];
    }
}
