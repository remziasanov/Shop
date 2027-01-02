<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Schemas;

use App\Enums\ReturnDisposition;
use App\Enums\ReturnReason;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\User;
use App\Services\Returns\ReturnLineState;
use App\Services\Returns\ReturnPresenter;
use App\Services\Returns\ReturnService;
use App\Services\Users\PermissionService;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/**
 * The draft form (RT-04, RT-05, RT-10, RT-11): one row for every position of the order, a quantity of 0 leaves it out.
 * The figures shown are a hint; the service calculates and checks everything again.
 */
final class OrderReturnForm
{
    private const SEARCH_LIMIT = 50;

    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Hidden::make('order_id'),
            Hidden::make('version'),
            Section::make(__('returns.form.section_header'))->columns(['default' => 1, 'md' => 2])->schema([
                Text::make(fn (Get $get): string => self::orderTitle((int) $get('order_id')))->columnSpanFull(),
                Text::make(fn (Get $get): string => (string) self::warning((int) $get('order_id')))
                    ->color('warning')
                    ->visible(fn (Get $get): bool => self::warning((int) $get('order_id')) !== null)
                    ->columnSpanFull(),
                Select::make('reason')
                    ->label(__('returns.fields.reason'))->helperText(__('returns.hints.reason'))
                    ->options(ReturnReason::options())
                    ->required()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                        $reason = ReturnReason::tryFrom((string) $state);

                        if ($reason === null) {
                            return;
                        }

                        $default = app(ReturnService::class)->defaultDisposition($reason)->value;
                        $order = self::order((int) $get('order_id'));
                        $states = $order === null ? [] : self::lineStates($order);
                        $lines = (array) $get('lines');

                        foreach ($lines as $key => $line) {
                            if (! ($states[self::keyOfLine($line)]->gone ?? true)) {
                                $lines[$key]['disposition'] = $default;
                            }
                        }

                        $set('lines', $lines);
                    }),
                Textarea::make('reason_comment')
                    ->label(__('returns.fields.reason_comment'))->helperText(__('returns.hints.reason_comment'))
                    ->maxLength(500)
                    ->required(fn (Get $get): bool => $get('reason') === ReturnReason::Other->value),
                TextInput::make('delivery_refund')
                    ->label(__('returns.fields.delivery_refund'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    ->suffix('₽')
                    ->helperText(fn (Get $get): string => __('returns.hints.delivery_refund', ['amount' => self::deliveryLeft((int) $get('order_id'))])),
            ]),
            Section::make(__('returns.form.section_lines'))->schema([
                // Plain inputs in one view: a component per field would cost seconds and most of the memory of the
                // hosting on an order of hundreds of positions. The service checks every value.
                ViewField::make('lines')
                    ->hiddenLabel()
                    ->view('filament.returns.lines')
                    ->viewData(fn (Get $get): array => self::linesData((int) $get('order_id'), (array) $get('lines'))),
                // RT-05: a position beyond the first MAX_LINES of a long order is found here and added to the list.
                Select::make('add_line')
                    ->label(__('returns.form.add_line'))
                    ->helperText(__('returns.hints.add_line'))
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->dehydrated(false)
                    ->visible(fn (Get $get): bool => self::linesData((int) $get('order_id'), (array) $get('lines'))['hidden'] > 0)
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => self::searchHidden((int) $get('order_id'), (array) $get('lines'), $search))
                    ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => self::optionLabel((int) $get('order_id'), $value))
                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                        $set('lines', self::withLine((int) $get('order_id'), (array) $get('lines'), $state, $get('reason')));
                        $set('add_line', null);
                    }),
            ]),
        ]);
    }

    /**
     * The form state of a new or saved draft: the positions that can still be returned and those the draft already has,
     * at most {@see ReturnService::MAX_LINES} of them, in the order of the order. A quantity of 0 leaves one out.
     *
     * @return array<string, mixed>
     */
    public static function state(Order $order, ?OrderReturn $return = null): array
    {
        $service = app(ReturnService::class);
        $saved = $return?->items()->get()->keyBy(fn (OrderReturnItem $line): int|string => ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id));
        $default = $return === null ? null : $service->defaultDisposition($return->reason)->value;
        $states = self::lineStates($order);
        $room = max(0, ReturnService::MAX_LINES - ($saved?->count() ?? 0));
        $lines = [];

        foreach ($states as $id => $state) {
            /** @var ReturnLineState $state */
            $line = $saved?->get($id);

            if ($line === null) {
                if ($state->available() === 0 || $room === 0) {
                    continue;
                }

                $room--;
            }

            $lines[] = $line === null ? self::newLine($state, $default) : [
                'order_item_id' => $state->item->id,
                'order_item_component_id' => $state->component?->id,
                'qty' => $line->qty,
                'disposition' => $line->disposition->value,
                // Only a lowered amount is shown; an empty field means «по расчёту».
                'amount' => $line->amount !== $line->calc_amount ? $line->amount : null,
            ];
        }

        return [
            'order_id' => $order->id,
            'version' => $return === null ? 1 : $return->version,
            'reason' => $return?->reason->value,
            'reason_comment' => $return?->reason_comment,
            'delivery_refund' => $return === null || $return->delivery_refund === '0.00' ? null : $return->delivery_refund,
            'lines' => $lines,
        ];
    }

    /**
     * The positions that are not in the form yet, found by article or name.
     *
     * @param  array<int|string, mixed>  $lines  the form state
     * @return array<int|string, string> option label by state key
     */
    private static function searchHidden(int $orderId, array $lines, string $search): array
    {
        $order = self::order($orderId);
        $needle = mb_strtolower(trim($search));

        if ($order === null || $needle === '') {
            return [];
        }

        $shown = array_flip(array_map(self::keyOfLine(...), $lines));
        $found = [];

        foreach (self::lineStates($order) as $key => $state) {
            if ($state->available() === 0 || isset($shown[$key]) || ! str_contains(mb_strtolower($state->sku().' '.$state->name()), $needle)) {
                continue;
            }

            $found[$key] = self::title($state);

            if (count($found) === self::SEARCH_LIMIT) {
                break;
            }
        }

        return $found;
    }

    private static function optionLabel(int $orderId, mixed $key): ?string
    {
        $order = self::order($orderId);
        $state = $order === null || ! is_scalar($key) ? null : (self::lineStates($order)[$key] ?? null);

        return $state === null ? null : self::title($state);
    }

    private static function title(ReturnLineState $state): string
    {
        return $state->sku().' — '.$state->name().' ('.__('returns.form.available', ['count' => $state->available()]).')';
    }

    /**
     * The lines with the chosen position added at the end; unchanged for a position that is already there.
     *
     * @param  array<int|string, mixed>  $lines
     * @return array<int|string, mixed>
     */
    private static function withLine(int $orderId, array $lines, mixed $key, mixed $reason): array
    {
        $order = self::order($orderId);
        $state = $order === null || ! is_scalar($key) ? null : (self::lineStates($order)[$key] ?? null);

        if ($state === null || $state->available() === 0 || isset(array_flip(array_map(self::keyOfLine(...), $lines))[$key])) {
            return $lines;
        }

        $chosen = ReturnReason::tryFrom((string) $reason);
        $lines[] = self::newLine($state, $chosen === null ? null : app(ReturnService::class)->defaultDisposition($chosen)->value);

        return $lines;
    }

    /** @return array<string, mixed> a row of the form with nothing to return yet */
    private static function newLine(ReturnLineState $state, ?string $default): array
    {
        return [
            'order_item_id' => $state->item->id,
            'order_item_component_id' => $state->component?->id,
            'qty' => 0,
            'disposition' => $state->gone ? ReturnDisposition::WriteOff->value : ($default ?? ReturnDisposition::Restock->value),
            'amount' => null,
        ];
    }

    /**
     * What the lines view shows next to the inputs, read from the order, never from the form.
     *
     * @param  array<int|string, mixed>  $lines  the form state
     * @return array{states: array<int|string, ReturnLineState>, hidden: int, mayReduce: bool}
     */
    private static function linesData(int $orderId, array $lines): array
    {
        $order = self::order($orderId);
        $states = $order === null ? [] : self::lineStates($order);
        $shown = array_flip(array_map(self::keyOfLine(...), $lines));
        $hidden = count(array_filter($states, fn (ReturnLineState $state): bool => $state->available() > 0 && ! isset($shown[$state->key()])));

        return ['states' => $states, 'hidden' => $hidden, 'mayReduce' => self::mayReduce()];
    }

    /** The state key of a row of the form; the service checks it again. */
    private static function keyOfLine(mixed $line): int|string
    {
        if (! is_array($line)) {
            return 0;
        }

        return ReturnLineState::keyOf((int) ($line['order_item_id'] ?? 0), (int) ($line['order_item_component_id'] ?? 0) ?: null);
    }

    /**
     * @return array<int|string, ReturnLineState> once per request
     */
    private static function lineStates(Order $order): array
    {
        return self::once('return-lines:'.$order->id, fn (): array => app(ReturnService::class)->lineStates($order));
    }

    private static function order(int $id): ?Order
    {
        return self::once('return-order:'.$id, fn (): ?Order => Order::query()->find($id));
    }

    /**
     * Remembers a value for the current request: the form asks for the order several times in one render.
     *
     * @template T
     *
     * @param  Closure(): T  $value
     * @return T
     */
    private static function once(string $key, Closure $value): mixed
    {
        $attributes = request()->attributes;

        if (! $attributes->has($key)) {
            $attributes->set($key, $value());
        }

        return $attributes->get($key);
    }

    private static function orderTitle(int $id): string
    {
        $order = self::order($id);

        return $order === null ? '' : __('returns.form.order', [
            'number' => $order->number,
            'name' => $order->customer_name,
            'total' => ReturnPresenter::money((string) $order->total),
        ]);
    }

    /** RT-02: a warning only, the decision is the staff member's. */
    private static function warning(int $id): ?string
    {
        $order = self::order($id);
        $days = $order === null ? null : app(ReturnService::class)->lateDays($order);

        return $days === null ? null : __('returns.form.late', ['days' => $days, 'limit' => app(WarehouseSettings::class)->returns_warn_days]);
    }

    private static function deliveryLeft(int $id): string
    {
        $order = self::order($id);

        return Money::format($order === null ? 0 : app(ReturnService::class)->deliveryLeft($order));
    }

    private static function mayReduce(): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(PermissionService::class)->allows($user, 'orders.edit_prices');
    }
}
