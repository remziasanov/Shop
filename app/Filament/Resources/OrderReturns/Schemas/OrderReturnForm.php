<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Schemas;

use App\Enums\ReturnDisposition;
use App\Enums\ReturnReason;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Returns\ReturnAmounts;
use App\Services\Returns\ReturnPresenter;
use App\Services\Returns\ReturnService;
use App\Services\Users\PermissionService;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
                    ->label(__('returns.fields.reason'))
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

                        foreach ((array) $get('lines') as $key => $line) {
                            if (! ($line['gone'] ?? false)) {
                                $set('lines.'.$key.'.disposition', $default);
                            }
                        }
                    }),
                Textarea::make('reason_comment')
                    ->label(__('returns.fields.reason_comment'))
                    ->maxLength(500)
                    ->required(fn (Get $get): bool => $get('reason') === ReturnReason::Other->value),
                TextInput::make('delivery_refund')
                    ->label(__('returns.fields.delivery_refund'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    ->suffix('₽')
                    ->helperText(fn (Get $get): string => __('returns.form.delivery_hint', ['amount' => self::deliveryLeft((int) $get('order_id'))])),
            ]),
            Section::make(__('returns.form.section_lines'))->schema([
                Repeater::make('lines')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->columns(['default' => 1, 'md' => 3])
                    ->itemLabel(fn (array $state): string => (string) ($state['title'] ?? ''))
                    ->schema([
                        Hidden::make('order_item_id'),
                        Hidden::make('gone'),
                        Hidden::make('title'),
                        Hidden::make('net'),
                        Hidden::make('item_qty'),
                        Hidden::make('returned'),
                        Hidden::make('calculated'),
                        Text::make(fn (Get $get): string => __('returns.form.line_state', [
                            'sold' => (int) $get('item_qty'),
                            'returned' => (int) $get('returned'),
                            'available' => max(0, (int) $get('item_qty') - (int) $get('returned')),
                        ]).($get('gone') ? ' '.__('returns.warnings.gone_short') : ''))->columnSpanFull(),
                        TextInput::make('qty')
                            ->label(__('returns.fields.qty'))
                            ->integer()
                            ->minValue(0)
                            ->maxValue(fn (Get $get): int => max(0, (int) $get('item_qty') - (int) $get('returned')))
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set) => $set('amount', null)),
                        Select::make('disposition')
                            ->label(__('returns.fields.disposition'))
                            ->options(fn (Get $get): array => $get('gone')
                                ? [ReturnDisposition::WriteOff->value => ReturnDisposition::WriteOff->label()]
                                : ReturnDisposition::options())
                            ->selectablePlaceholder(false)
                            ->native(false),
                        TextInput::make('amount')
                            ->label(__('returns.fields.amount'))
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->suffix('₽')
                            ->readOnly(fn (): bool => ! self::mayReduce())
                            ->placeholder(fn (Get $get): string => self::calculated($get))
                            ->helperText(fn (Get $get): string => __('returns.form.amount_hint', ['amount' => self::calculated($get)])),
                    ]),
            ]),
        ]);
    }

    /**
     * The form state of a new or saved draft.
     *
     * @return array<string, mixed>
     */
    public static function state(Order $order, ?OrderReturn $return = null): array
    {
        $service = app(ReturnService::class);
        $saved = $return?->items()->get()->keyBy('order_item_id');
        $default = $return === null ? null : $service->defaultDisposition($return->reason)->value;
        $lines = [];

        foreach ($service->lineStates($order) as $id => $state) {
            $line = $saved?->get($id);

            if ($state->available() === 0 && $line === null) {
                continue;
            }

            $lines[] = [
                'order_item_id' => $id,
                'gone' => $state->gone,
                'title' => $state->item->sku.' — '.$state->item->displayName(),
                'net' => $state->net,
                'item_qty' => $state->item->qty,
                'returned' => $state->returned,
                'calculated' => $state->calculated,
                'qty' => $line === null ? 0 : $line->qty,
                'disposition' => $line !== null ? $line->disposition->value : ($state->gone ? ReturnDisposition::WriteOff->value : ($default ?? ReturnDisposition::Restock->value)),
                // Only a lowered amount is shown; an empty field means «по расчёту».
                'amount' => $line !== null && $line->amount !== $line->calc_amount ? $line->amount : null,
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

    private static function calculated(Get $get): string
    {
        $qty = (int) $get('qty');

        if ($qty <= 0) {
            return '—';
        }

        return Money::format(app(ReturnAmounts::class)->calculate((int) $get('net'), (int) $get('item_qty'), (int) $get('returned'), $qty, (int) $get('calculated')));
    }

    private static function order(int $id): ?Order
    {
        return Order::query()->find($id);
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
