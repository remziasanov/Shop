<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TagKind;
use App\Exceptions\CertificateException;
use App\Exceptions\SalesException;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\Orders\Concerns\ShipmentActions;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\CreditControls;
use App\Filament\Support\TagControls;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificatePayments;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Shipments\ShipmentService;
use App\Services\Export\OrderPdfRenderer;
use App\Services\Orders\NewRequestsCounter;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentData;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\PaymentNotifier;
use App\Services\Orders\PaymentSummary;
use App\Services\Orders\ShippingCarriers;
use App\Services\Orders\StaffOptions;
use App\Services\Orders\StatusTransitions;
use App\Services\Orders\TrackingData;
use App\Services\Returns\ReturnService;
use App\Services\Sales\CheckoutMethods;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Settings\SalesSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * @property Order $record
 */
class ViewOrder extends ViewRecord
{
    use ShipmentActions;

    protected static string $resource = OrderResource::class;

    protected function resolveRecord(int|string $key): Model
    {
        /** @var Order $order */
        $order = parent::resolveRecord($key);

        return $order->load(['items.product', 'statusHistory.user', 'statusHistory.order', 'createdBy', 'manager', 'payments.user']);
    }

    public function getTitle(): string
    {
        return $this->record->number;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->editContentsAction(),
            $this->returnAction(),
            $this->createOrderFromInquiryAction(),
            $this->changeStatusAction(),
            $this->extendAction(),
            $this->moveDueAction(),
            $this->managerAction(),
            $this->managerCommentAction(),
            TagControls::cardAction(TagKind::Order),
            $this->paymentActions(),
            ...$this->certificateActions(),
            $this->trackingAction(),
            $this->shipmentActions(),
            Action::make('print')
                ->label(__('admin_orders.actions.print'))
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn (): string => route('admin.orders.print', $this->record))
                ->openUrlInNewTab(),
            // CX-13: the PDF document of the order (invoice or blank), to print or save.
            Action::make('print_pdf')
                ->label(__('customer_export.admin.print_pdf'))
                // GC-16: a certificate covers the whole order: there is no invoice to form.
                ->disabled(fn (): bool => app(OrderPdfRenderer::class)->unavailableReason($this->record) !== null)
                ->tooltip(fn (): ?string => app(OrderPdfRenderer::class)->unavailableReason($this->record))
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->color('gray')
                ->url(fn (): string => route('admin.orders.pdf', $this->record))
                ->openUrlInNewTab(),
            DeleteAction::make()
                ->label(__('admin_orders.actions.delete'))
                // PS-05: a paid request warns about the refund.
                ->modalDescription(fn (): string => trim((string) $this->paidWarning().' '.__('help_actions.orders.delete')))
                ->using(function (Order $record): bool {
                    try {
                        app(OrderService::class)->delete($record, $this->actor());
                    } catch (SalesException $e) {
                        // RT-21: a posted return refuses the deletion.
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                        throw new Halt;
                    }

                    return true;
                })
                ->successRedirectUrl(fn (): string => OrderResource::getUrl('index')),
        ];
    }

    /**
     * OE-01: «Редактировать состав» before the handover; in other statuses it stays visible but disabled, with the reason.
     */
    private function editContentsAction(): Action
    {
        return Action::make('edit_contents')
            ->label(__('order_edit.actions.edit'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (): bool => $this->record->type !== OrderType::Inquiry && Gate::allows('editItems', $this->record))
            ->disabled(fn (): bool => ! OrderEditor::isEditable($this->record))
            ->tooltip(fn (): ?string => OrderEditor::blockReason($this->record))
            ->url(fn (): ?string => OrderEditor::isEditable($this->record) ? OrderResource::getUrl('edit-contents', ['record' => $this->record]) : null);
    }

    /**
     * RT-21: «Оформить возврат»; outside RT-02, or with nothing left to return, it stays visible but disabled with the
     * reason.
     */
    private function returnAction(): Action
    {
        $blocked = fn (): ?string => app(ReturnService::class)->blockReason($this->record);

        return Action::make('create_return')
            ->label(__('returns.actions.create'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (): bool => $this->record->type !== OrderType::Inquiry && app(WarehouseSettings::class)->returns_enabled && Gate::allows('create', OrderReturn::class))
            ->disabled(fn (): bool => $blocked() !== null)
            ->tooltip(fn (): ?string => $blocked())
            ->url(fn (): ?string => $blocked() === null ? OrderReturnResource::getUrl('create', ['order' => $this->record->id]) : null);
    }

    /**
     * OE-12: «Создать заказ из заявки» on an open inquiry that has no order yet.
     */
    private function createOrderFromInquiryAction(): Action
    {
        return Action::make('create_order')
            ->label(__('order_edit.actions.create_order'))
            ->icon(Heroicon::OutlinedShoppingBag)
            ->visible(fn (): bool => $this->record->type === OrderType::Inquiry
                && in_array($this->record->status, [OrderStatus::New, OrderStatus::InProgress], true)
                && Gate::allows('createFromInquiry', $this->record)
                && ! Order::query()->where('source_order_id', $this->record->id)->exists())
            ->url(fn (): string => OrderResource::getUrl('edit-contents', ['record' => $this->record]));
    }

    private function changeStatusAction(): Action
    {
        return Action::make('change_status')
            ->label(__('admin_orders.actions.change_status'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->modalDescription(__('help_actions.orders.status'))
            ->visible(fn (): bool => Gate::allows('update', $this->record) && $this->allowedStatuses() !== [])
            ->fillForm(fn (): array => $this->trackingState())
            ->schema([
                Select::make('status')
                    ->label(__('admin_orders.actions.status'))->helperText(__('admin_orders.hints.status'))
                    ->options(fn (): array => collect($this->allowedStatuses())
                        ->mapWithKeys(fn (OrderStatus $status): array => [$status->value => $status->label($this->record->type)])
                        ->all())
                    ->required()
                    ->live()
                    ->native(false),
                DateTimePicker::make('reserved_until')
                    ->label(__('admin_orders.actions.reserved_until'))
                    ->helperText(__('admin_orders.hints.reserved_until'))
                    ->seconds(false)
                    ->minDate(now())
                    ->visible(fn (Get $get): bool => $this->record->type === OrderType::Reservation
                        && $this->record->status === OrderStatus::New
                        && $get('status') === OrderStatus::Reserved->value),
                // PS-05: cancelling a paid request warns about the refund; nothing is refunded by itself.
                Text::make(fn (): string => (string) $this->paidWarning())
                    ->color('danger')
                    ->visible(fn (Get $get): bool => $get('status') === OrderStatus::Cancelled->value && $this->paidWarning() !== null),
                // SH-09: the parcel of a cancelled order may be called back; a failure never blocks the cancellation.
                Text::make(fn (): string => __('shipments.messages.order_warning', ['carrier' => (string) $this->shipment()?->carrier->label()]))
                    ->color('warning')
                    ->visible(fn (Get $get): bool => $get('status') === OrderStatus::Cancelled->value && $this->cancelsShipment()),
                Checkbox::make('cancel_shipment')
                    ->label(__('shipments.actions.cancel_with_order'))->helperText(__('admin_orders.hints.cancel_shipment'))
                    ->visible(fn (Get $get): bool => $get('status') === OrderStatus::Cancelled->value && $this->cancelsShipment()),
                // TR-05: the service and the number at «Отправлен».
                ...$this->trackingFields(fn (Get $get): bool => $get('status') === OrderStatus::Shipped->value, required: fn (): bool => $this->desk()->tracking_required),
                Textarea::make('comment')
                    ->label(__('admin_orders.actions.comment'))
                    ->helperText(__('admin_orders.hints.comment'))
                    ->maxLength(1000)
                    ->rows(3),
            ])
            ->action(function (array $data): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                $to = OrderStatus::from((string) $data['status']);
                $until = filled($data['reserved_until'] ?? null) ? Carbon::parse($data['reserved_until']) : null;

                $tracking = $to === OrderStatus::Shipped && $this->tracksOrder() ? $this->trackingData($data) : null;

                try {
                    app(OrderService::class)->changeStatus($this->record, $to, $this->actor(), $data['comment'] ?? null, $until, tracking: $tracking);
                } catch (SalesException $e) {
                    Notification::make()->danger()->title(__('admin_orders.actions.status_failed'))->body($e->getMessage())->send();

                    return;
                }

                if ($to === OrderStatus::Cancelled && ($data['cancel_shipment'] ?? false) && $this->actor() !== null && $this->cancelsShipment()
                    && ! app(ShipmentService::class)->cancelWithOrder($this->record, $this->actor())) {
                    Notification::make()->warning()->title(__('shipments.problems.cancel_failed'))->persistent()->send();
                }

                $this->record->unsetRelation('cardShipment');
                $this->afterChange();

                Notification::make()->success()
                    ->title(__('admin_orders.actions.status_changed', ['status' => $to->label($this->record->type)]))
                    ->send();
            });
    }

    /** SH-09: the order has a registered shipment this staff member may cancel. */
    private function cancelsShipment(): bool
    {
        $shipment = $this->shipment();

        return $shipment !== null && app(DeliveryFeatures::class)->shipments() && app(ShipmentService::class)->cancellable($shipment)
            && $this->mayShipment('shipments.create');
    }

    private function extendAction(): Action
    {
        return Action::make('extend')
            ->label(__('admin_orders.actions.extend'))
            ->icon(Heroicon::OutlinedClock)
            ->visible(fn (): bool => Gate::allows('update', $this->record)
                && $this->record->type === OrderType::Reservation
                && in_array($this->record->status, [OrderStatus::New, OrderStatus::Reserved], true))
            ->schema([
                TextInput::make('hours')
                    ->label(__('admin_orders.actions.extend_hours'))->helperText(__('admin_orders.hints.extend_hours'))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(24 * 90)
                    ->required()
                    ->default(fn (): int => app(SalesSettings::class)->reservation_hours),
            ])
            ->action(function (array $data): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                try {
                    app(OrderService::class)->extendReservation($this->record, (int) $data['hours'], $this->actor());
                } catch (SalesException $e) {
                    Notification::make()->danger()->title(__('admin_orders.actions.extend_failed'))->body($e->getMessage())->send();

                    return;
                }

                $this->afterChange();

                Notification::make()->success()
                    ->title(__('admin_orders.actions.extended', ['date' => $this->record->reserved_until?->format('d.m.Y H:i')]))
                    ->send();
            });
    }

    /**
     * CR-05: «Перенести срок оплаты» with a reason; the service checks `credit.manage` again.
     */
    private function moveDueAction(): Action
    {
        return Action::make('move_due')
            ->label(__('b2b.credit.move_due'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (): bool => $this->record->credit_account_id !== null && $this->record->status !== OrderStatus::Cancelled
                && CreditControls::mayManage())
            ->fillForm(fn (): array => ['date' => $this->record->payment_due_at?->toDateString()])
            ->schema([
                DatePicker::make('date')->label(__('b2b.credit.due'))->helperText(__('admin_orders.hints.move_due_date'))->required(),
                Textarea::make('reason')->label(__('b2b.credit.reason'))->helperText(__('admin_orders.hints.move_due_reason'))->required()->maxLength(500),
            ])
            ->action(function (array $data): void {
                try {
                    $actor = $this->actor();
                    abort_unless($actor !== null, 403);
                    app(CreditService::class)->moveDueDate($this->record->id, CarbonImmutable::parse((string) $data['date']), (string) $data['reason'], $actor);
                } catch (SalesException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $this->afterChange();
                Notification::make()->success()->title(__('b2b.credit.moved'))->send();
            });
    }

    /**
     * RP-12: «Ответственный», only with the responsible manager interface.
     */
    private function managerAction(): Action
    {
        $visible = fn (): bool => $this->desk()->manager_field_enabled && Gate::allows('update', $this->record);

        return Action::make('manager')
            ->label(__('order_desk.manager.action'))
            ->icon(Heroicon::OutlinedUser)
            ->color('gray')
            ->visible($visible)
            ->fillForm(fn (): array => ['manager_id' => $this->record->manager_id, 'version' => $this->record->version])
            ->schema([
                Hidden::make('version'),
                Select::make('manager_id')
                    ->label(__('order_desk.manager.field'))->helperText(__('admin_orders.hints.manager'))
                    ->options(fn (): array => StaffOptions::assignable($this->record->manager_id))
                    ->placeholder(__('order_desk.manager.none'))
                    ->native(false),
            ])
            ->action(function (array $data) use ($visible): void {
                abort_unless($visible(), 403);
                $actor = $this->actor();
                abort_if($actor === null, 403);

                try {
                    app(OrderService::class)->setManager(
                        $this->record->id,
                        (int) $data['version'],
                        filled($data['manager_id'] ?? null) ? (int) $data['manager_id'] : null,
                        $actor,
                    );
                } catch (SalesException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $this->afterChange();

                Notification::make()->success()->title(__('order_desk.manager.saved'))->send();
            });
    }

    private function managerCommentAction(): Action
    {
        return Action::make('manager_comment')
            ->label(__('admin_orders.actions.manager_comment'))
            ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('update', $this->record))
            ->fillForm(fn (): array => ['manager_comment' => $this->record->manager_comment])
            ->schema([
                Textarea::make('manager_comment')
                    ->label(__('admin_orders.view.manager_comment'))->helperText(__('order_edit.hints.manager_comment'))
                    ->maxLength(5000)
                    ->rows(5),
            ])
            ->action(function (array $data): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                $comment = trim((string) ($data['manager_comment'] ?? ''));
                // OE-07/OE-08: one transaction moves the comment, the version and the change log.
                $actor = $this->actor();
                abort_if($actor === null, 403);

                try {
                    app(OrderEditor::class)->saveManagerComment($this->record->id, $comment === '' ? null : $comment, $actor);
                } catch (SalesException $e) {
                    // The order was deleted while the form was open: a notification instead of a 500.
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $this->record->refresh();

                Notification::make()->success()->title(__('admin_orders.actions.manager_comment_saved'))->send();
            });
    }

    /**
     * GC-18: «Оплатить сертификатом» (a plain page: the code stays out of Livewire) and «Вернуть на сертификат». The
     * service checks the rights, the status and the version again.
     *
     * @return list<Action>
     */
    private function certificateActions(): array
    {
        $allowed = fn (): bool => $this->record->type === OrderType::Order
            && in_array($this->record->status, CertificatePayments::STAFF_STATUSES, true)
            && app(PermissionService::class)->allowsCurrent('gift_certificates.redeem')
            && app(PermissionService::class)->allowsCurrent('orders.update');

        return [
            Action::make('pay_with_certificate')
                ->label(__('certificates.redeem.action'))
                ->icon(Heroicon::OutlinedGift)
                ->color('gray')
                ->visible(fn (): bool => app(CertificateFeatures::class)->enabled() && $allowed() && CertificatePayments::due($this->record) > 0)
                ->url(fn (): string => route('admin.certificates.redeem', $this->record)),
            Action::make('detach_certificate')
                ->label(__('certificates.order.detach'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('gray')
                ->visible(fn (): bool => (float) $this->record->certificate_amount > 0 && $allowed())
                ->requiresConfirmation()
                ->modalDescription(fn (): string => __('certificates.order.detach_confirm', ['amount' => Money::format(Money::fromRubles($this->record->certificate_amount))]))
                ->fillForm(fn (): array => ['version' => $this->record->version])
                ->schema([Hidden::make('version'), $this->creditReasonField()])
                ->action(function (array $data): void {
                    try {
                        app(CertificatePayments::class)->detachByStaff($this->record->id, (int) $data['version'], $this->actor(), $data['credit_reason'] ?? null);
                    } catch (SalesException|CertificateException $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                        throw new Halt;
                    }

                    $this->record->refresh();
                    Notification::make()->success()->title(__('certificates.order.detached'))->send();
                }),
        ];
    }

    /**
     * PS-04: the payment actions of the card; each one checks the permission and the version on the server.
     */
    private function paymentActions(): ActionGroup
    {
        $summary = fn (): PaymentSummary => PaymentSummary::of($this->record);
        $visible = fn (): bool => Gate::allows('managePayment', $this->record);

        return ActionGroup::make([
            Action::make('mark_paid')
                ->label(__('payments.actions.mark_paid'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->visible(fn (): bool => $visible() && PaymentSummary::acceptsPayments($this->record) && $summary()->remaining() > 0)
                ->requiresConfirmation()
                ->modalDescription(fn (): string => __('payments.actions.mark_paid_confirm', ['amount' => Money::format($summary()->remaining())]))
                ->fillForm(fn (): array => ['version' => $this->record->version, 'notify' => true])
                ->schema([
                    Hidden::make('version'),
                    $this->notifyToggle([PaymentLedger::EVENT_PAID]),
                ])
                ->action(fn (array $data) => $this->pay(fn (PaymentLedger $ledger, User $actor) => $ledger->markPaid(
                    $this->record->id, (int) $data['version'], $actor, notify: (bool) ($data['notify'] ?? false),
                ), __('payments.actions.done_payment'))),
            Action::make('add_payment')
                ->label(__('payments.actions.add'))
                ->icon(Heroicon::OutlinedBanknotes)
                ->visible(fn (): bool => $visible() && PaymentSummary::acceptsPayments($this->record))
                ->fillForm(fn (): array => [
                    'version' => $this->record->version,
                    'amount' => $summary()->remaining() > 0 ? Money::toRubles($summary()->remaining()) : null,
                    'paid_at' => now()->format('Y-m-d H:i'),
                    'method' => array_key_exists((string) $this->record->payment_method, $this->methodOptions()) ? $this->record->payment_method : null,
                    'notify' => true,
                ])
                ->schema([
                    Hidden::make('version'),
                    $this->amountField()->helperText(__('payments.hints.amount')),
                    $this->paidAtField(),
                    Select::make('method')
                        ->label(__('payments.fields.method'))->helperText(__('payments.hints.method'))
                        ->options(fn (): array => $this->methodOptions() + [PaymentLedger::OTHER_METHOD => __('payments.other_method')])
                        ->live()
                        ->native(false),
                    TextInput::make('method_other')
                        ->label(__('payments.fields.method_other'))
                        ->maxLength(100)
                        ->required()
                        ->visible(fn (Get $get): bool => $get('method') === PaymentLedger::OTHER_METHOD),
                    Textarea::make('comment')->label(__('payments.fields.comment'))->helperText(__('payments.hints.comment'))->maxLength(255)->rows(2),
                    Checkbox::make('allow_overpayment')->label(__('payments.fields.allow_overpayment'))->helperText(__('payments.hints.allow_overpayment')),
                    $this->notifyToggle([PaymentLedger::EVENT_PAID, PaymentLedger::EVENT_PARTIAL]),
                ])
                ->action(fn (array $data) => $this->pay(fn (PaymentLedger $ledger, User $actor) => $ledger->recordPayment(
                    $this->record->id,
                    (int) $data['version'],
                    new PaymentData(
                        amount: Money::fromRubles((string) $data['amount']),
                        paidAt: Carbon::parse((string) $data['paid_at']),
                        method: ($data['method'] ?? null) === PaymentLedger::OTHER_METHOD ? ($data['method_other'] ?? null) : ($data['method'] ?? null),
                        comment: $data['comment'] ?? null,
                        allowOverpayment: (bool) ($data['allow_overpayment'] ?? false),
                        notify: (bool) ($data['notify'] ?? false),
                    ),
                    $actor,
                ), __('payments.actions.done_payment'))),
            Action::make('refund')
                ->label(__('payments.actions.refund'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('danger')
                ->visible(fn (): bool => $visible() && $summary()->paid > 0)
                ->fillForm(fn (): array => [
                    'version' => $this->record->version,
                    'amount' => Money::toRubles($summary()->paid),
                    'paid_at' => now()->format('Y-m-d H:i'),
                    'notify' => true,
                ])
                ->schema([
                    Hidden::make('version'),
                    $this->amountField()->helperText(__('payments.hints.refund_amount')),
                    $this->paidAtField(),
                    Textarea::make('comment')->label(__('payments.fields.comment'))->helperText(__('payments.hints.refund_comment'))->required()->maxLength(255)->rows(2),
                    $this->creditReasonField(),
                    $this->notifyToggle([PaymentLedger::EVENT_REFUND]),
                ])
                ->action(fn (array $data) => $this->pay(fn (PaymentLedger $ledger, User $actor) => $ledger->refund(
                    $this->record->id,
                    (int) $data['version'],
                    new PaymentData(
                        amount: Money::fromRubles((string) $data['amount']),
                        paidAt: Carbon::parse((string) $data['paid_at']),
                        comment: $data['comment'] ?? null,
                        notify: (bool) ($data['notify'] ?? false),
                        creditReason: $data['credit_reason'] ?? null,
                    ),
                    $actor,
                ), __('payments.actions.done_refund'))),
            Action::make('void_payment')
                ->label(__('payments.actions.void'))
                ->icon(Heroicon::OutlinedXCircle)
                ->color('gray')
                ->modalDescription(__('help_actions.orders.void_payment'))
                ->visible(fn (): bool => $visible() && $this->record->payments->whereNull('voided_at')->isNotEmpty())
                ->fillForm(fn (): array => ['version' => $this->record->version])
                ->schema([
                    Hidden::make('version'),
                    Select::make('operation')
                        ->label(__('payments.fields.operation'))->helperText(__('payments.hints.operation'))
                        ->options(fn (): array => $this->record->payments->whereNull('voided_at')->mapWithKeys(fn (OrderPayment $row): array => [
                            $row->id => $row->paid_at->format('d.m.Y H:i').' · '.$row->kind->label().' · '.Money::format(Money::fromRubles($row->amount)),
                        ])->all())
                        ->required()
                        ->native(false),
                    Textarea::make('reason')->label(__('payments.fields.reason'))->helperText(__('payments.hints.void_reason'))->required()->maxLength(255)->rows(2),
                    $this->creditReasonField(),
                ])
                ->action(fn (array $data) => $this->pay(fn (PaymentLedger $ledger, User $actor) => $ledger->void(
                    $this->record->id, (int) $data['version'], (int) $data['operation'], (string) $data['reason'], $actor,
                    creditReason: $data['credit_reason'] ?? null,
                ), __('payments.actions.done_void'))),
        ])
            ->label(__('payments.actions.group'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->button()
            ->color('gray')
            ->visible($visible);
    }

    /** CR-08: why the debt of a deferred order may grow above the limit; only with `credit.override`. */
    private function creditReasonField(): TextInput
    {
        return TextInput::make('credit_reason')
            ->label(__('b2b.credit.override_reason'))->helperText(__('admin_orders.hints.credit_reason'))
            ->maxLength(500)
            ->visible(fn (): bool => $this->record->credit_account_id !== null && app(CreditService::class)->enabled()
                && app(PermissionService::class)->allowsCurrent('credit.override'));
    }

    private function amountField(): TextInput
    {
        return TextInput::make('amount')
            ->label(__('payments.fields.amount'))
            ->numeric()
            ->required()
            ->minValue(0.01)
            ->step('0.01')
            ->suffix('₽');
    }

    private function paidAtField(): DateTimePicker
    {
        return DateTimePicker::make('paid_at')
            ->label(__('payments.fields.paid_at'))
            ->helperText(__('payments.hints.paid_at'))
            ->seconds(false)
            ->required()
            ->maxDate(now()->endOfMinute());
    }

    /**
     * PS-07: «Уведомить покупателя», offered (and ticked) only for the events the shop reports.
     *
     * @param  list<string>  $events
     */
    private function notifyToggle(array $events): Checkbox
    {
        $enabled = fn (): bool => array_any($events, fn (string $event): bool => app(PaymentNotifier::class)->isEventEnabled($event));

        return Checkbox::make('notify')->label(__('payments.fields.notify'))->helperText(__('payments.hints.notify'))->visible($enabled);
    }

    /**
     * @return array<string, string> the active payment methods, name => name
     */
    private function methodOptions(): array
    {
        $names = array_map(fn ($option): string => $option->name, app(CheckoutMethods::class)->allPayments());

        return array_combine($names, $names);
    }

    /**
     * @param  Closure(PaymentLedger, User): mixed  $operation
     */
    private function pay(Closure $operation, string $done): void
    {
        abort_unless(Gate::allows('managePayment', $this->record), 403);
        $actor = $this->actor();
        abort_if($actor === null, 403);

        try {
            $operation(app(PaymentLedger::class), $actor);
        } catch (InvalidArgumentException) {
            // The `numeric` rule of the field lets `1e3` through, money does not.
            Notification::make()->danger()->title(__('payments.actions.failed'))->body(__('order_edit.errors.amount_invalid'))->send();

            return;
        } catch (SalesException $e) {
            Notification::make()->danger()->title(__('payments.actions.failed'))->body($e->getMessage())->send();
            $this->afterChange();

            return;
        }

        $this->afterChange();
        Notification::make()->success()->title($done)->send();
    }

    /** PS-05: «Заказ оплачен на N ₽», while payment marks are on and something is paid. */
    private function paidWarning(): ?string
    {
        $paid = PaymentSummary::of($this->record)->paid;

        return $this->desk()->payments_enabled && $paid > 0 ? __('payments.warning', ['amount' => Money::format($paid)]) : null;
    }

    /**
     * TR-05: «Трек-номер» in `confirmed`, `ready` and `shipped`; read-only afterwards.
     */
    private function trackingAction(): Action
    {
        return Action::make('tracking')
            ->label(__('order_desk.tracking.action'))
            ->icon(Heroicon::OutlinedTruck)
            ->color('gray')
            ->visible(fn (): bool => $this->tracksOrder() && OrderService::allowsTracking($this->record) && Gate::allows('update', $this->record))
            ->fillForm(fn (): array => [
                ...$this->trackingState(),
                'version' => $this->record->version,
                'notify' => $this->desk()->tracking_notify_shipped,
            ])
            ->schema([
                Hidden::make('version'),
                ...$this->trackingFields(fn (): bool => true, required: fn (): bool => false),
                Checkbox::make('notify')
                    ->label(__('order_desk.tracking.notify'))
                    ->helperText(__('order_desk.hints.tracking_notify'))
                    ->visible(fn (): bool => $this->record->status === OrderStatus::Shipped),
            ])
            ->action(function (array $data): void {
                abort_unless($this->tracksOrder() && Gate::allows('update', $this->record), 403);
                $actor = $this->actor();
                abort_if($actor === null, 403);

                try {
                    app(OrderService::class)->setTracking($this->record->id, (int) $data['version'], $this->trackingData($data), $actor, (bool) ($data['notify'] ?? false));
                } catch (SalesException $e) {
                    Notification::make()->danger()->title(__('order_desk.tracking.failed'))->body($e->getMessage())->send();
                    $this->afterChange();

                    return;
                }

                $this->afterChange();
                Notification::make()->success()->title(__('order_desk.tracking.saved'))->send();
            });
    }

    /**
     * The service, the number and, for a service without a template, the address.
     *
     * @param  Closure  $visible  when the fields are shown (while the feature is on)
     * @param  Closure(): bool  $required
     * @return list<Field>
     */
    private function trackingFields(Closure $visible, Closure $required): array
    {
        $shown = fn (Get $get): bool => $this->tracksOrder() && (bool) app()->call($visible, ['get' => $get]);
        $carriers = fn (): ShippingCarriers => app(ShippingCarriers::class);

        return [
            Select::make('tracking_carrier')
                ->label(__('order_desk.tracking.carrier'))
                ->helperText(__('order_desk.hints.tracking_carrier'))
                ->options(fn (): array => $carriers()->options($this->record->shipping_carrier))
                ->required($required)
                ->live()
                ->native(false)
                ->visible($shown),
            TextInput::make('tracking_number')
                ->label(__('order_desk.tracking.number'))
                ->helperText(__('order_desk.hints.tracking_number'))
                ->required($required)
                ->maxLength(100)
                ->visible($shown),
            TextInput::make('tracking_url')
                ->label(__('order_desk.tracking.url'))
                ->helperText(__('order_desk.hints.tracking_url'))
                ->maxLength(500)
                ->visible(fn (Get $get): bool => $shown($get) && filled($get('tracking_carrier')) && ! $carriers()->hasTemplate((string) $get('tracking_carrier'))),
        ];
    }

    /**
     * @return array{tracking_carrier: string|null, tracking_number: string|null, tracking_url: string|null}
     */
    private function trackingState(): array
    {
        return [
            'tracking_carrier' => $this->record->shipping_carrier,
            'tracking_number' => $this->record->tracking_number,
            'tracking_url' => $this->record->tracking_url,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function trackingData(array $data): TrackingData
    {
        return new TrackingData($data['tracking_carrier'] ?? null, $data['tracking_number'] ?? null, $data['tracking_url'] ?? null);
    }

    private function tracksOrder(): bool
    {
        return $this->desk()->tracking_enabled && $this->record->type === OrderType::Order;
    }

    private function desk(): OrderDeskSettings
    {
        return app(OrderDeskSettings::class);
    }

    /**
     * @return list<OrderStatus>
     */
    private function allowedStatuses(): array
    {
        return app(StatusTransitions::class)->allowed($this->record->type, $this->record->status);
    }

    private function actor(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private function afterChange(): void
    {
        app(NewRequestsCounter::class)->forget();
        $this->record->refresh()->load(['items.product', 'statusHistory.user', 'statusHistory.order', 'payments.user']);
    }
}
