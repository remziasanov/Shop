<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Actions;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Exceptions\SalesException;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Certificates\CertificatePayments;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\PaymentNotifier;
use App\Services\Orders\PaymentSummary;
use App\Services\Returns\RefundMark;
use App\Services\Returns\ReturnService;
use App\Services\Sales\CheckoutMethods;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * The actions of a return (RT-06, RT-09, RT-13, RT-22), shared by the view and edit pages. The service checks the
 * rights, the switch and the versions again.
 */
final class ReturnActions
{
    /** The value of the method list that lets the person type another one. */
    private const OTHER = PaymentLedger::OTHER_METHOD;

    /** «Провести» with the preview of RT-06; the versions the person saw go with the form. */
    public static function post(): Action
    {
        return Action::make('post')
            ->label(__('returns.actions.post'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Draft && Gate::allows('post', $record))
            ->modalHeading(fn (OrderReturn $record): string => __('returns.actions.post_heading', ['number' => $record->number]))
            ->modalDescription(__('help_actions.warehouse.return_post'))
            ->modalWidth('4xl')
            ->modalSubmitActionLabel(__('returns.actions.post'))
            ->fillForm(fn (OrderReturn $record): array => [
                'version' => $record->refresh()->version,
                'order_version' => $record->order->refresh()->version,
                'mark_refunded' => false,
                'paid_at' => now()->format('Y-m-d H:i'),
                'notify' => true,
                ...(Money::fromRubles($record->order->certificate_amount) > 0 ? ['certificate_refund' => Money::toRubles(app(ReturnService::class)->certificatePart($record->refresh()))] : []),
            ])
            ->modalContent(fn (OrderReturn $record): View => view('filament.returns.preview', [
                'preview' => app(ReturnService::class)->preview($record->refresh()),
            ]))
            ->schema(fn (OrderReturn $record): array => [
                Hidden::make('version'),
                Hidden::make('order_version'),
                ...self::certificateFields($record),
                ...self::refundFields($record),
                Checkbox::make('notify')
                    ->label(__('returns.fields.notify'))->helperText(__('returns.hints.notify'))
                    ->visible(fn (): bool => app(WarehouseSettings::class)->returns_notify_customer),
            ])
            ->action(function (OrderReturn $record, array $data): void {
                $refund = ($data['mark_refunded'] ?? false) ? self::mark($data) : null;
                $return = self::run(fn (ReturnService $service, User $user): OrderReturn => $service->post(
                    $record->id, (int) ($data['order_version'] ?? 0), (int) ($data['version'] ?? 0), $user,
                    $refund, (bool) ($data['notify'] ?? false),
                    certificatePart: self::certificatePart($data),
                ));
                Notification::make()->success()->title(__('returns.actions.posted', ['number' => $return->number]))->send();
                redirect(OrderReturnResource::getUrl('view', ['record' => $return]));
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancelReturn')
            ->label(__('returns.actions.cancel'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Posted && Gate::allows('post', $record))
            ->modalHeading(fn (OrderReturn $record): string => __('returns.actions.cancel_heading', ['number' => $record->number]))
            ->modalDescription(fn (OrderReturn $record): string => implode(' ', array_filter([
                __('returns.actions.cancel_description'),
                app(ReturnService::class)->creditWarning($record),
            ])))
            ->fillForm(fn (OrderReturn $record): array => ['version' => $record->refresh()->version])
            ->schema([Hidden::make('version'), Textarea::make('reason')->label(__('returns.fields.cancel_reason'))->helperText(__('returns.hints.cancel_reason'))->required()->maxLength(500)])
            ->action(function (OrderReturn $record, array $data): void {
                self::run(fn (ReturnService $service, User $user): OrderReturn => $service->cancel(
                    $record->id, (string) $data['reason'], (int) ($data['version'] ?? 0), $user,
                ));
                Notification::make()->success()->title(__('returns.actions.cancelled', ['number' => $record->number]))->send();
                redirect(OrderReturnResource::getUrl('view', ['record' => $record]));
            });
    }

    /** RT-13: «Отметить возврат денег» while no active refund is linked. */
    public static function markRefunded(): Action
    {
        return Action::make('markRefunded')
            ->label(__('returns.actions.mark_refunded'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Posted
                && $record->activeRefund() === null && PaymentLedger::moneyPart($record) > 0 && self::mayRefund($record))
            ->modalHeading(fn (OrderReturn $record): string => __('returns.actions.mark_refunded_heading', ['number' => $record->number]))
            ->modalDescription(fn (OrderReturn $record): string => __('returns.actions.mark_refunded_description', [
                'amount' => Money::format(min(PaymentLedger::moneyPart($record), PaymentSummary::of($record->order)->paid)),
            ]))
            ->fillForm(fn (OrderReturn $record): array => ['version' => $record->refresh()->version, 'paid_at' => now()->format('Y-m-d H:i'), 'notify' => false])
            ->schema([
                Hidden::make('version'),
                ...self::moneyFields(),
                Checkbox::make('notify')->label(__('payments.fields.notify'))->helperText(__('returns.hints.notify_money'))
                    ->visible(fn (): bool => app(PaymentNotifier::class)->isEventEnabled(PaymentLedger::EVENT_REFUND)),
            ])
            ->action(function (OrderReturn $record, array $data): void {
                self::run(fn (ReturnService $service, User $user): OrderReturn => $service->markRefunded(
                    $record->id, (int) ($data['version'] ?? 0), self::mark($data), $user, (bool) ($data['notify'] ?? false),
                ));
                Notification::make()->success()->title(__('returns.actions.refund_marked'))->send();
                redirect(OrderReturnResource::getUrl('view', ['record' => $record]));
            });
    }

    public static function delete(): Action
    {
        return Action::make('deleteReturn')
            ->label(__('returns.actions.delete'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (OrderReturn $record): bool => Gate::allows('delete', $record))
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.warehouse.return_delete'))
            // The version the person saw goes with the confirmation, as for posting and cancelling.
            ->fillForm(fn (OrderReturn $record): array => ['version' => $record->refresh()->version])
            ->schema([Hidden::make('version')])
            ->action(function (OrderReturn $record, array $data): void {
                self::run(function (ReturnService $service, User $user) use ($record, $data): bool {
                    $service->delete($record->id, (int) ($data['version'] ?? 0), $user);

                    return true;
                });
                Notification::make()->success()->title(__('returns.actions.deleted'))->send();
                redirect(OrderReturnResource::getUrl('index'));
            });
    }

    /** RT-22: the statement is a plain link; the controller checks the right and the switch. */
    public static function statement(): Action
    {
        return Action::make('statement')
            ->label(__('returns.actions.statement'))
            ->icon(Heroicon::OutlinedDocumentArrowDown)
            ->color('gray')
            ->visible(fn (OrderReturn $record): bool => Gate::allows('view', $record))
            ->url(fn (OrderReturn $record): string => route('admin.returns.pdf', $record), shouldOpenInNewTab: true);
    }

    /** «Движение по документу»: the stock journal filtered by the number. */
    public static function movements(): Action
    {
        return Action::make('movements')
            ->label(__('returns.actions.movements'))
            ->icon(Heroicon::OutlinedArrowsUpDown)
            ->color('gray')
            ->visible(fn (OrderReturn $record): bool => $record->posted_at !== null && StockMovementResource::canAccess())
            ->url(fn (OrderReturn $record): string => StockMovementResource::getUrl('index', ['filters' => [
                'period' => ['preset' => 'custom', 'from' => $record->posted_at?->toDateString(), 'until' => ($record->cancelled_at ?? now())->toDateString()],
                'source_type' => ['value' => StockDocumentType::CustomerReturn->value],
            ], 'search' => $record->number]));
    }

    // ------------------------------------------------------------------

    /**
     * The «Сразу отметить возврат денег» block of the posting form, only when money can go back (RT-13).
     *
     * @return list<Field>
     */
    private static function refundFields(OrderReturn $return): array
    {
        if (! self::mayRefund($return)) {
            return [];
        }

        return [
            Checkbox::make('mark_refunded')->label(__('returns.fields.mark_refunded'))->helperText(__('returns.hints.mark_refunded'))->live(),
            ...array_map(fn (Field $field): Field => $field->visible(fn (Get $get): bool => (bool) $get('mark_refunded')), self::moneyFields()),
        ];
    }

    /**
     * GC-22: «На сертификат, ₽» of the posting form of an order paid with a certificate, within the allowed bounds
     * (the service checks them again).
     *
     * @return list<Field>
     */
    private static function certificateFields(OrderReturn $return): array
    {
        if (Money::fromRubles($return->order->certificate_amount) <= 0) {
            return [];
        }

        $split = app(ReturnService::class)->preview($return)['certificate'];

        return $split === null ? [] : [
            TextInput::make('certificate_refund')
                ->label(__('returns.tender.field'))
                ->helperText(__('returns.hints.certificate_refund', ['min' => Money::format($split['min']), 'max' => Money::format($split['max'])])
                    .(app(CertificatePayments::class)->returnBurns($return->order) ? ' '.__('returns.hints.certificate_refund_burns') : ''))
                ->required()
                ->numeric()
                ->step('0.01'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function certificatePart(array $data): ?int
    {
        $value = str_replace(',', '.', trim((string) ($data['certificate_refund'] ?? '')));

        if ($value === '') {
            return null;
        }

        // Anything that is not an amount is refused by the bounds of the service.
        return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value) === 1 ? Money::fromRubles($value) : -1;
    }

    /** RT-13: payment marks on, the right `orders.payment` and something paid. */
    public static function mayRefund(OrderReturn $return): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(OrderDeskSettings::class)->payments_enabled
            && app(PaymentLedger::class)->mayManage($user) && PaymentSummary::of($return->order)->paid > 0;
    }

    /**
     * @return list<Field>
     */
    private static function moneyFields(): array
    {
        $methods = array_map(fn ($option): string => $option->name, app(CheckoutMethods::class)->allPayments());

        return [
            DateTimePicker::make('paid_at')->label(__('payments.fields.paid_at'))->helperText(__('returns.hints.paid_at'))->seconds(false)->required()->maxDate(now()->endOfMinute()),
            Select::make('method')
                ->label(__('payments.fields.method'))->helperText(__('returns.hints.method'))
                ->options(array_combine($methods, $methods) + [self::OTHER => __('payments.other_method')])
                ->live()
                ->native(false),
            TextInput::make('method_other')->label(__('payments.fields.method_other'))->maxLength(100)->required()
                ->visible(fn (Get $get): bool => $get('method') === self::OTHER),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function mark(array $data): RefundMark
    {
        $method = $data['method'] ?? null;

        return new RefundMark(
            filled($data['paid_at'] ?? null) ? Carbon::parse((string) $data['paid_at']) : null,
            $method === self::OTHER ? ($data['method_other'] ?? null) : $method,
        );
    }

    /**
     * @template T
     *
     * @param  Closure(ReturnService, User): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            return $work(app(ReturnService::class), $user);
        } catch (SalesException|AuthorizationException $e) {
            Notification::make()->danger()->title($e instanceof SalesException ? $e->getMessage() : __('returns.errors.forbidden'))->persistent()->send();

            throw new Halt;
        }
    }
}
